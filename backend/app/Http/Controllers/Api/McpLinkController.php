<?php

namespace App\Http\Controllers\Api;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\EventSourcing\Exceptions\DomainRuleException;
use App\Domain\Integration\Commands\AuthorizeMcpLink;
use App\Domain\Integration\Services\ApplicationClientTrustPolicy;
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
 * OAuth2クライアントの信頼(`OAuthClientTrustController`。docs/changesets/20261227-oauth-client-trust)も同じJWTを受ける。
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
            new OA\Response(response: 200, description: 'クライアント名・redirect先ホスト・redirect_uris(登録済みのリダイレクトURL)・client_state(OAuth2クライアントの状態。記録済みはその状態、未記録は自動信頼ルールの評価の予測 recorded=false)・is_client_trusted・is_client_blocked・許可項目・キャンセルURL'),
            new OA\Response(response: 422, description: '署名・期限が不正'),
        ],
    )]
    public function show(Request $request, McpLinkRequestVerifier $verifier, McpLinkScopePolicy $scopePolicy, ApplicationClientTrustPolicy $trustPolicy): JsonResponse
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

        // 表示・許可・記録が同じ判定(stateOf)を使う。表示(GET)では何も書かない(未記録は予測を返す)。
        $client = $trustPolicy->stateOf($claims['client_id'], $claims['redirect_uris'], $claims['verified'], $claims['client_name']);

        return response()->json(['data' => [
            'client_name' => $claims['client_name'],
            'redirect_host' => $claims['redirect_host'],
            'redirect_uris' => $claims['redirect_uris'],
            'client_state' => $client->toArray(),
            'is_client_trusted' => $client->trusted,
            'is_client_blocked' => $client->blocked,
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
        responses: [new OA\Response(response: 201, description: 'redirect_url'), new OA\Response(response: 422, description: '署名・callback・nonce・スコープの検証エラー。ブロック中のOAuth2クライアントは error_code=client_blocked')],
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
}
