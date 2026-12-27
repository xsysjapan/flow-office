<?php

namespace App\Http\Controllers\Api;

use App\Domain\AccessControl\Services\EffectiveAccessResolver;
use App\Domain\EventSourcing\CommandBus;
use App\Domain\EventSourcing\Exceptions\DomainRuleException;
use App\Domain\Integration\Commands\AuthorizeMcpLink;
use App\Domain\Integration\Commands\RequestMcpClientTrust;
use App\Domain\Integration\Commands\TrustMcpClient;
use App\Domain\Integration\Services\McpClientTrustPolicy;
use App\Domain\Integration\Services\McpLinkRequestVerifier;
use App\Domain\Integration\Services\McpLinkScopePolicy;
use App\Http\Controllers\Controller;
use App\Models\McpTrustRequestLink;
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
            new OA\Response(response: 200, description: 'クライアント名・検証済みか(mcpの検証済み OR 組織の認定 OR 接続先の認定)・組織の認定済みか・認定できるか(権限と未認定)・redirect先ホスト・redirect_uris(登録済みのリダイレクトURI)・is_destination_trusted(全てのURIが認定済みの接続先に一致するか)・許可項目・キャンセルURL'),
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
            'pending_trust_request' => $this->pendingTrustRequest($claims['client_id'], $request->user()->id),
            'redirect_host' => $claims['redirect_host'],
            'redirect_uris' => $claims['redirect_uris'],
            'is_destination_trusted' => $trustPolicy->isDestinationTrusted($claims['redirect_uris']),
            'scopes' => $scopePolicy->describe($claims['scopes']),
            'cancel_url' => McpLinkRequestVerifier::appendQuery(
                $claims['callback'],
                'error=access_denied&nonce='.$claims['nonce'],
            ),
        ]]);
    }

    /**
     * 本人が同じクライアントについて依頼中(下書き・承認待ち)の認定の依頼。無ければnull。
     *
     * @return array{workflow_request_id: string}|null
     */
    private function pendingTrustRequest(string $clientId, string $userId): ?array
    {
        $link = McpTrustRequestLink::query()->open()
            ->where('client_id', $clientId)
            ->where('requester_user_id', $userId)
            ->first();

        return $link === null ? null : ['workflow_request_id' => $link->workflow_request_id];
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
            redirectUris: $claims['redirect_uris'],
        ));

        return response()->json(['data' => ['client_id' => $clientId, 'certified' => true]]);
    }

    #[OA\Post(
        path: '/users/me/integrations/mcp-link-requests/certification-requests',
        operationId: 'integrations.mcpLinkCertificationRequest',
        summary: 'MCPクライアントの認定を管理者に依頼する(UC-I005。一般社員が承認者を指定する)',
        description: '署名付きrequest(JWT)のclient_id・名前・接続先ホストだけを依頼する(ボディでclient_idを受けない)。依頼は承認の申請(subject_type=mcp_client)になり、承認されると組織として認定される。認定済み・依頼者が管理権限を持つ・承認者に管理権限が無い・同じクライアントの依頼中の申請がある場合は422。',
        tags: ['API・MCP連携'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['request', 'approver_user_id', 'purpose'], properties: [
            new OA\Property(property: 'request', type: 'string', description: 'mcp/が発行した署名付きrequest(JWT)'),
            new OA\Property(property: 'approver_user_id', type: 'string', format: 'uuid', description: '承認者(mcp_client.trust を持つ社員)'),
            new OA\Property(property: 'purpose', type: 'string', description: '利用目的(必須・自由記述)'),
        ])),
        responses: [
            new OA\Response(response: 201, description: '依頼した(data.workflow_request_id = 作成された申請のID)'),
            new OA\Response(response: 422, description: '署名・期限・callbackの検証エラー、認定済み、依頼者が管理権限を持つ、承認者に管理権限が無い(approver_user_id)、依頼中の重複'),
        ],
    )]
    public function requestCertification(Request $request, McpLinkRequestVerifier $verifier, CommandBus $commandBus): JsonResponse
    {
        $data = $request->validate([
            'request' => ['required', 'string'],
            'approver_user_id' => ['required', 'string', 'exists:users,id'],
            'purpose' => ['required', 'string'],
        ]);

        try {
            $claims = $verifier->verify($data['request']);
        } catch (DomainRuleException $exception) {
            throw ValidationException::withMessages(['request' => $exception->getMessage()]);
        }
        if (! $verifier->isCallbackAllowed($claims['callback'])) {
            throw ValidationException::withMessages(['request' => '許可されていない戻り先です。']);
        }

        $commandBus->dispatch(new RequestMcpClientTrust(
            clientId: $claims['client_id'],
            clientName: $claims['client_name'],
            redirectHost: $claims['redirect_host'],
            requesterUserId: $request->user()->id,
            approverUserId: $data['approver_user_id'],
            purpose: $data['purpose'],
            redirectUris: $claims['redirect_uris'],
        ));

        // 依頼の申請は同じ連鎖の中で作られる(Reactor)。依頼中の行(本人・同じクライアント)から申請のIDを引く。
        $link = McpTrustRequestLink::query()->open()
            ->where('client_id', $claims['client_id'])
            ->where('requester_user_id', $request->user()->id)
            ->firstOrFail();

        return response()->json(['data' => ['workflow_request_id' => $link->workflow_request_id]], 201);
    }
}
