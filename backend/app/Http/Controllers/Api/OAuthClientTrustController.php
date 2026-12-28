<?php

namespace App\Http\Controllers\Api;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\Integration\Commands\ChangeOAuthClientRefreshPolicy;
use App\Domain\Integration\Commands\TrustOAuthClient;
use App\Domain\Integration\Commands\UntrustOAuthClient;
use App\Domain\Integration\Services\ApplicationClientTrustPolicy;
use App\Domain\Integration\Services\OAuthClientAccessResolver;
use App\Domain\Integration\Support\McpRefreshTokenPolicy;
use App\Domain\Integration\Support\OAuthClientContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

/**
 * OAuth2クライアントの信頼・信頼解除・リフレッシュトークンの更新方式の変更(ログイン済みの全ユーザー。権限は要らない。
 * docs/changesets/20261227-oauth-client-trust 論点4・4-2)。
 *
 * 操作できるclient_idは、自分が関わるものだけ(署名付き`request`のclient_id、または自分の失効していない連携のclient_id)。無関係な・存在しない
 * client_idは404。管理者(`oauth_client.manage`/`oauth_client.trust`)は全てのclient_idを操作できる。1回の呼び出しで1つのCommandを発行する(原則17)。
 * ブロックは管理者のみ(`OAuthClientBlockController`)。
 */
#[OA\Tag(name: 'OAuth2クライアント', description: 'OAuth2クライアントの信頼・リフレッシュトークンの更新方式(ログイン済みの全ユーザー。自分が関わるクライアントに限る)')]
class OAuthClientTrustController extends Controller
{
    #[OA\Post(
        path: '/oauth-clients/{clientId}/trust',
        operationId: 'oauthClients.trust',
        summary: 'OAuth2クライアントを信頼する(ログイン済みの全ユーザー。自分が関わるクライアントに限る)',
        description: '信頼済みなら何もせず200。client_idは、署名付きrequest(body。許可リクエストのclient_idが一致するもの)か、自分の失効していない連携のclient_idに限る(無関係・不存在は404)。未記録のクライアントは、名前・リダイレクトURLを署名クレームか連携から取って記録する。管理者は全てのclient_idを操作できる。変更者・日時は記録され、画面・監査ログに出る。',
        tags: ['OAuth2クライアント'],
        parameters: [new OA\Parameter(name: 'clientId', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        requestBody: new OA\RequestBody(required: false, content: new OA\JsonContent(properties: [new OA\Property(property: 'request', type: 'string', nullable: true, description: 'mcp/が発行した署名付きrequest(JWT)')])),
        responses: [
            new OA\Response(response: 200, description: 'data: OAuth2クライアントの状態(client_id・client_name・redirect_uris・recorded・trusted・trust_basis・rule_snapshots・blocked・refresh_token_policy・is_confidential・trusted_changed_by_name・trusted_changed_at・blocked_changed_by_name・blocked_changed_at・rule_match)'),
            new OA\Response(response: 404, description: '自分が関わらない・存在しないclient_id'),
            new OA\Response(response: 422, description: '署名・期限・callbackの検証エラー、削除済みのクライアント'),
            new OA\Response(response: 429, description: 'スロットル(1分10回)'),
        ],
    )]
    public function trust(Request $request, string $clientId, OAuthClientAccessResolver $resolver, CommandBus $commandBus, ApplicationClientTrustPolicy $policy): JsonResponse
    {
        $data = $request->validate(['request' => ['sometimes', 'nullable', 'string']]);
        $context = $resolver->resolveForUser($request->user(), $clientId, $data['request'] ?? null);

        $commandBus->dispatch(new TrustOAuthClient($clientId, $request->user()->id, $context));

        return $this->state($policy, $clientId, $context);
    }

    #[OA\Delete(
        path: '/oauth-clients/{clientId}/trust',
        operationId: 'oauthClients.untrust',
        summary: 'OAuth2クライアントの信頼を解除する(ログイン済みの全ユーザー。自分が関わるクライアントに限る)',
        description: '未信頼なら何もせず200。解除しても既存の連携は止まらない(新しい許可・許可する操作の拡大で更新系を許可しなくなる)。client_idの範囲・404・スロットルは信頼と同じ。',
        tags: ['OAuth2クライアント'],
        parameters: [new OA\Parameter(name: 'clientId', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        requestBody: new OA\RequestBody(required: false, content: new OA\JsonContent(properties: [new OA\Property(property: 'request', type: 'string', nullable: true)])),
        responses: [
            new OA\Response(response: 200, description: 'data: OAuth2クライアントの状態'),
            new OA\Response(response: 404, description: '自分が関わらない・存在しないclient_id'),
            new OA\Response(response: 422, description: '署名・期限・callbackの検証エラー'),
            new OA\Response(response: 429, description: 'スロットル(1分10回)'),
        ],
    )]
    public function untrust(Request $request, string $clientId, OAuthClientAccessResolver $resolver, CommandBus $commandBus, ApplicationClientTrustPolicy $policy): JsonResponse
    {
        $data = $request->validate(['request' => ['sometimes', 'nullable', 'string']]);
        $context = $resolver->resolveForUser($request->user(), $clientId, $data['request'] ?? null);

        $commandBus->dispatch(new UntrustOAuthClient($clientId, $request->user()->id, $context));

        return $this->state($policy, $clientId, $context);
    }

    #[OA\Patch(
        path: '/oauth-clients/{clientId}/refresh-policy',
        operationId: 'oauthClients.refreshPolicy',
        summary: 'OAuth2クライアントのリフレッシュトークンの更新方式を変える(ログイン済みの全ユーザー。自分が関わるクライアントに限る)',
        description: 'rotate=更新のたびに新しいリフレッシュトークンを発行・reuse=固定(規格から外れる例外)。同じ値なら何もせず200。変更は次の更新から効く。機密クライアントは、この値にかかわらずmcp側が常に固定。client_idの範囲・404・スロットルは信頼と同じ。',
        tags: ['OAuth2クライアント'],
        parameters: [new OA\Parameter(name: 'clientId', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['refresh_token_policy'], properties: [
            new OA\Property(property: 'refresh_token_policy', type: 'string', enum: ['rotate', 'reuse']),
            new OA\Property(property: 'request', type: 'string', nullable: true),
        ])),
        responses: [
            new OA\Response(response: 200, description: 'data: OAuth2クライアントの状態'),
            new OA\Response(response: 404, description: '自分が関わらない・存在しないclient_id'),
            new OA\Response(response: 422, description: '入力・署名の検証エラー'),
            new OA\Response(response: 429, description: 'スロットル(1分10回)'),
        ],
    )]
    public function refreshPolicy(Request $request, string $clientId, OAuthClientAccessResolver $resolver, CommandBus $commandBus, ApplicationClientTrustPolicy $policy): JsonResponse
    {
        $data = $request->validate([
            'refresh_token_policy' => ['required', 'string', 'in:'.implode(',', McpRefreshTokenPolicy::values())],
            'request' => ['sometimes', 'nullable', 'string'],
        ]);
        $context = $resolver->resolveForUser($request->user(), $clientId, $data['request'] ?? null);

        $commandBus->dispatch(new ChangeOAuthClientRefreshPolicy($clientId, $data['refresh_token_policy'], $request->user()->id, $context));

        return $this->state($policy, $clientId, $context);
    }

    private function state(ApplicationClientTrustPolicy $policy, string $clientId, OAuthClientContext $context): JsonResponse
    {
        return response()->json(['data' => $policy->stateOf($clientId, $context->redirectUris, $context->preRegistered, $context->clientName)->toArray()]);
    }
}
