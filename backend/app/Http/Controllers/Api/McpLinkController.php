<?php

namespace App\Http\Controllers\Api;

use App\Domain\AccessControl\Services\EffectiveAccessResolver;
use App\Domain\EventSourcing\CommandBus;
use App\Domain\EventSourcing\Exceptions\DomainRuleException;
use App\Domain\Integration\Commands\AuthorizeMcpLink;
use App\Domain\Integration\Commands\TrustMcpClient;
use App\Domain\Integration\Services\McpClientTrustPolicy;
use App\Domain\Integration\Services\McpLinkRequestVerifier;
use App\Domain\Integration\Services\McpLinkScopePolicy;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use OpenApi\Attributes as OA;

/**
 * UC-I004: AIクライアントのMCP連携の承認ページ(フロントの`/mcp-link`)向けAPI。
 * 署名付き`request`(mcp/が発行したJWT)の内容表示と、本人の承認によるワンタイムコードの発行。
 * 管理者による認定(`certify`。docs/changesets/20261220-trusted-mcp-clients・UC-I005)も同じJWTで受ける。
 */
#[OA\Tag(name: 'API・MCP連携', description: '個人API・MCP連携の登録・停止/削除')]
class McpLinkController extends Controller
{
    #[OA\Get(
        path: '/users/me/integrations/mcp-link-requests',
        operationId: 'integrations.mcpLinkRequest',
        summary: 'MCP連携の許可画面に表示する内容を取得する(UC-I004)',
        tags: ['API・MCP連携'],
        parameters: [new OA\Parameter(name: 'request', in: 'query', required: true, description: 'mcp/が発行した署名付きrequest(JWT)', schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: 'クライアント名・検証済みか(mcpの検証済み OR 組織の認定)・組織の認定済みか・認定できるか(権限と未認定)・redirect先ホスト・許可項目・キャンセルURL'),
            new OA\Response(response: 422, description: '署名・期限が不正'),
        ],
    )]
    public function show(Request $request, McpLinkRequestVerifier $verifier, McpLinkScopePolicy $scopePolicy, McpClientTrustPolicy $trustPolicy, EffectiveAccessResolver $access): JsonResponse
    {
        $data = $request->validate(['request' => ['required', 'string']]);

        try {
            $claims = $verifier->verify($data['request']);
        } catch (DomainRuleException $exception) {
            throw ValidationException::withMessages(['request' => $exception->getMessage()]);
        }
        if (! $verifier->isCallbackAllowed($claims['callback'])) {
            throw ValidationException::withMessages(['request' => '許可されていない戻り先です。']);
        }

        $certifiedByOrg = $trustPolicy->isCertified($claims['client_id']);

        return response()->json(['data' => [
            'client_name' => $claims['client_name'],
            'verified' => $trustPolicy->isVerified($claims),
            'certified_by_org' => $certifiedByOrg,
            'can_certify' => ! $certifiedByOrg && $access->hasGlobalPermission($request->user(), McpClientTrustPolicy::PERMISSION),
            // 認定依頼(段階B)。段階Aでは常にnull。
            'pending_trust_request' => null,
            'redirect_host' => $claims['redirect_host'],
            'scopes' => $scopePolicy->describe($claims['scopes']),
            'cancel_url' => McpLinkRequestVerifier::appendQuery(
                $claims['callback'],
                'error=access_denied&nonce='.$claims['nonce'],
            ),
        ]]);
    }

    #[OA\Post(
        path: '/users/me/integrations/mcp-link-codes',
        operationId: 'integrations.mcpLinkCode',
        summary: 'MCP連携を承認し、mcp/へ戻すワンタイムコード付きURLを発行する(UC-I004)',
        tags: ['API・MCP連携'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['request', 'scopes'], properties: [new OA\Property(property: 'request', type: 'string'), new OA\Property(property: 'scopes', type: 'array', items: new OA\Items(type: 'string'))])),
        responses: [new OA\Response(response: 201, description: 'redirect_url'), new OA\Response(response: 422, description: '署名・callback・nonce・スコープの検証エラー')],
    )]
    public function store(Request $request, CommandBus $commandBus): JsonResponse
    {
        $data = $request->validate([
            'request' => ['required', 'string'],
            'scopes' => ['required', 'array', 'min:1'],
            'scopes.*' => ['string'],
        ]);

        $result = $commandBus->dispatch(new AuthorizeMcpLink(
            userId: $request->user()->id,
            request: $data['request'],
            scopes: $data['scopes'],
        ));

        return response()->json(['data' => ['redirect_url' => $result['redirect_url']]], 201);
    }

    #[OA\Post(
        path: '/users/me/integrations/mcp-link-requests/certify',
        operationId: 'integrations.mcpLinkCertify',
        summary: 'MCPクライアントを組織として認定する(UC-I005。管理権限が必要)',
        description: '署名付きrequest(JWT)のclient_idだけを認定する(ボディでclient_idを受けない)。nonceは消費しない。認定しても本人の権限範囲の検証は緩まない。',
        tags: ['API・MCP連携'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['request'], properties: [new OA\Property(property: 'request', type: 'string', description: 'mcp/が発行した署名付きrequest(JWT)')])),
        responses: [
            new OA\Response(response: 200, description: '認定した(client_id・certified=true)'),
            new OA\Response(response: 403, description: '認定の権限(mcp_client.trust)が無い'),
            new OA\Response(response: 422, description: '署名・期限・callbackの検証エラー'),
        ],
    )]
    public function certify(Request $request, McpLinkRequestVerifier $verifier, CommandBus $commandBus): JsonResponse
    {
        $data = $request->validate(['request' => ['required', 'string']]);

        try {
            $claims = $verifier->verify($data['request']);
        } catch (DomainRuleException $exception) {
            throw ValidationException::withMessages(['request' => $exception->getMessage()]);
        }
        if (! $verifier->isCallbackAllowed($claims['callback'])) {
            throw ValidationException::withMessages(['request' => '許可されていない戻り先です。']);
        }

        $clientId = $commandBus->dispatch(new TrustMcpClient(
            clientId: $claims['client_id'],
            clientName: $claims['client_name'],
            redirectHost: $claims['redirect_host'],
            trustedByUserId: $request->user()->id,
        ));

        return response()->json(['data' => ['client_id' => $clientId, 'certified' => true]]);
    }
}
