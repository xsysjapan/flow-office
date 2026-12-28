<?php

namespace App\Http\Controllers\Api;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\Integration\Commands\DeleteOAuthClient;
use App\Domain\Integration\Commands\RegisterOAuthClient;
use App\Domain\Integration\Commands\UpdateOAuthClient;
use App\Domain\Integration\Services\OAuthClientDirectory;
use App\Domain\Integration\Support\McpRefreshTokenPolicy;
use App\Domain\Integration\Support\OAuthRedirectUriRule;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use OpenApi\Attributes as OA;

/**
 * 管理画面「OAuth2クライアント」: OAuth2クライアントの登録・変更・削除(docs/changesets/20261224-admin-oauth-client-management)。
 * 正はmcp側(Passport)。ここは管理API(権限 oauth_client.manage)と、その操作の履歴(stored_events)を担う。
 * 登録時の信頼(`is_trusted`)・リフレッシュトークンの更新方式の選択に追加の権限は要らない。信頼・ブロック・自動信頼ルールは別のController
 * (`OAuthClientTrustController`・`OAuthClientBlockController`・`OAuthAutoTrustRuleController`。docs/changesets/20261227-oauth-client-trust)。
 */
#[OA\Tag(name: 'OAuth2クライアント', description: '管理者によるOAuth2クライアントの登録・変更・削除(権限 oauth_client.manage)')]
class OAuthClientController extends Controller
{
    #[OA\Get(
        path: '/admin/oauth-clients',
        operationId: 'admin.oauthClients.index',
        summary: 'OAuth2クライアントの一覧(権限 oauth_client.manage)',
        description: 'mcpのクライアント一覧に、OAuth2クライアントの状態(client_state。信頼・ブロック・リフレッシュトークンの更新方式。未記録のクライアントは recorded=false と自動信頼ルールの評価の予測 rule_match)と連携数(integration_count。有効・無効化中の連携)を付けて返す。mcpに無く、backendに連携・記録だけが残るものは is_orphan=true で返す(削除で掃除できる)。ページングなし・名前昇順。mcpに接続できなければ422。',
        tags: ['OAuth2クライアント'],
        responses: [
            new OA\Response(response: 200, description: 'data: OAuth2クライアントの配列(client_id・name・redirect_uris・is_confidential・token_endpoint_auth_method・registration_type・registered_via(admin|pre_registered|dcr。admin=管理画面の登録、pre_registered=mcpの事前登録でregisteredなし(CLI)、dcr=動的登録)・client_state・integration_count・created_at・is_orphan)。token_endpoint_auth_methodはmcpの認証方式(none・client_secret_basic・client_secret_post)で、mcpに無い孤児はnull'),
            new OA\Response(response: 403, description: '権限 oauth_client.manage が無い'),
            new OA\Response(response: 422, description: 'MCPが未設定・接続できない'),
        ],
    )]
    public function index(OAuthClientDirectory $directory): JsonResponse
    {
        return response()->json(['data' => $directory->list()]);
    }

    #[OA\Post(
        path: '/admin/oauth-clients',
        operationId: 'admin.oauthClients.store',
        summary: 'OAuth2クライアントを登録する(権限 oauth_client.manage)',
        description: '公開クライアント(PKCE・シークレット無し。既定)か機密クライアントを登録する。機密のclient_secretはこの応答にだけ現れる(再表示不可)。is_trusted(既定 true)=登録と同時に信頼済みにする(根拠 admin_registered)。refresh_token_policy の既定は、自動信頼ルールの評価の値。',
        tags: ['OAuth2クライアント'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['name', 'redirect_uris'], properties: [
            new OA\Property(property: 'name', type: 'string', maxLength: 255),
            new OA\Property(property: 'redirect_uris', type: 'array', minItems: 1, maxItems: 10, items: new OA\Items(type: 'string')),
            new OA\Property(property: 'is_confidential', type: 'boolean', description: '機密クライアントにする(既定 false=公開)'),
            new OA\Property(property: 'is_trusted', type: 'boolean', description: '登録と同時に信頼済みにする(既定 true)'),
            new OA\Property(property: 'refresh_token_policy', type: 'string', enum: ['rotate', 'reuse'], nullable: true, description: 'リフレッシュトークンの更新方式(既定: 自動信頼ルールの評価)'),
        ])),
        responses: [
            new OA\Response(response: 201, description: '登録したOAuth2クライアント(一覧の項目 + client_secret。公開は null)'),
            new OA\Response(response: 403, description: '権限が無い(oauth_client.manage)'),
            new OA\Response(response: 422, description: '検証違反、またはMCPに接続できない'),
        ],
    )]
    public function store(Request $request, CommandBus $commandBus, OAuthClientDirectory $directory): JsonResponse
    {
        $data = $this->validatedClient($request);

        $result = $commandBus->dispatch(new RegisterOAuthClient(
            clientName: $data['name'],
            redirectUris: $data['redirect_uris'],
            isConfidential: (bool) ($data['is_confidential'] ?? false),
            trusted: (bool) ($data['is_trusted'] ?? true),
            registeredByUserId: $request->user()->id,
            refreshTokenPolicy: $data['refresh_token_policy'] ?? null,
        ));

        return response()->json([
            ...$directory->describe($result['client']),
            'client_secret' => $result['client_secret'],
        ], 201);
    }

    #[OA\Patch(
        path: '/admin/oauth-clients/{clientId}',
        operationId: 'admin.oauthClients.update',
        summary: 'OAuth2クライアントの名前・redirect URIを変更する(権限 oauth_client.manage)',
        description: '種別・シークレットは変えられない。DCR(動的登録)由来のOAuth2クライアントは編集できない(422)。存在しないものは404。信頼・ブロック・リフレッシュトークンの更新方式は変わらない。',
        tags: ['OAuth2クライアント'],
        parameters: [new OA\Parameter(name: 'clientId', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['name', 'redirect_uris'], properties: [
            new OA\Property(property: 'name', type: 'string', maxLength: 255),
            new OA\Property(property: 'redirect_uris', type: 'array', minItems: 1, maxItems: 10, items: new OA\Items(type: 'string')),
        ])),
        responses: [
            new OA\Response(response: 200, description: '変更後のOAuth2クライアント(一覧の項目)'),
            new OA\Response(response: 403, description: '権限が無い'),
            new OA\Response(response: 404, description: 'OAuth2クライアントが無い'),
            new OA\Response(response: 422, description: '検証違反、DCR由来で編集不可、またはMCPに接続できない'),
        ],
    )]
    public function update(Request $request, string $clientId, CommandBus $commandBus, OAuthClientDirectory $directory): JsonResponse
    {
        $data = $this->validatedClient($request);

        $client = $commandBus->dispatch(new UpdateOAuthClient(
            clientId: $clientId,
            clientName: $data['name'],
            redirectUris: $data['redirect_uris'],
            updatedByUserId: $request->user()->id,
        ));

        return response()->json($directory->describe($client));
    }

    #[OA\Delete(
        path: '/admin/oauth-clients/{clientId}',
        operationId: 'admin.oauthClients.destroy',
        summary: 'OAuth2クライアントを削除する(権限 oauth_client.manage)',
        description: 'mcp側のトークン・OAuth2クライアントを削除し、その有効・無効化中の連携を全て削除(理由 client_deleted)する。ブロックとは別の操作で、元に戻せない。冪等(存在しなくても204。mcpに無くてもbackendに残る連携・記録は掃除する)。',
        tags: ['OAuth2クライアント'],
        parameters: [new OA\Parameter(name: 'clientId', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 204, description: '削除した(または元から無い)'),
            new OA\Response(response: 403, description: '権限が無い'),
            new OA\Response(response: 422, description: 'MCPに接続できない'),
        ],
    )]
    public function destroy(Request $request, string $clientId, CommandBus $commandBus): Response
    {
        $commandBus->dispatch(new DeleteOAuthClient(
            clientId: $clientId,
            deletedByUserId: $request->user()->id,
        ));

        return response()->noContent();
    }

    /**
     * 名前・redirect URIの検証(登録と変更で同じ規則。決定4・R6)。件数(1〜10)・各2048文字以内・重複不可(正規化後)。
     *
     * @return array{name: string, redirect_uris: array<int, string>, is_confidential?: bool, is_trusted?: bool, refresh_token_policy?: ?string}
     */
    private function validatedClient(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'redirect_uris' => ['required', 'array', 'min:1', 'max:'.OAuthRedirectUriRule::MAX_COUNT],
            'redirect_uris.*' => ['required', function (string $attribute, mixed $value, \Closure $fail) {
                $problem = OAuthRedirectUriRule::problem($value);
                if ($problem !== null) {
                    $fail($problem);
                }
            }],
            'is_confidential' => ['sometimes', 'boolean'],
            'is_trusted' => ['sometimes', 'boolean'],
            'refresh_token_policy' => ['sometimes', 'nullable', 'string', 'in:'.implode(',', McpRefreshTokenPolicy::values())],
        ], [
            'redirect_uris.required' => 'リダイレクトURIを1件以上指定してください。',
            'redirect_uris.array' => 'リダイレクトURIは配列で指定してください。',
            'redirect_uris.min' => 'リダイレクトURIは1件以上指定してください。',
            'redirect_uris.max' => 'リダイレクトURIは'.OAuthRedirectUriRule::MAX_COUNT.'件までです。',
            'redirect_uris.*.required' => 'リダイレクトURIを空にすることはできません。',
        ]);

        $normalized = array_map(fn (string $uri) => OAuthRedirectUriRule::normalize($uri), $data['redirect_uris']);
        if (count(array_unique($normalized)) !== count($normalized)) {
            throw ValidationException::withMessages(['redirect_uris' => ['redirect URIが重複しています。']]);
        }

        return $data;
    }
}
