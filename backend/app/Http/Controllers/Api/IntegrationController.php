<?php

namespace App\Http\Controllers\Api;

use App\Domain\AccessControl\Services\EffectiveAccessResolver;
use App\Domain\EventSourcing\CommandBus;
use App\Domain\Integration\Services\ApplicationClientTrustPolicy;
use App\Domain\Integration\Services\IntegrationScopeChangePolicy;
use App\Domain\Integration\Commands\ChangeIntegrationScopes;
use App\Domain\Integration\Commands\DisableIntegration;
use App\Domain\Integration\Commands\EnableIntegration;
use App\Domain\Integration\Commands\RegisterIntegration;
use App\Domain\Integration\Commands\ReissueIntegrationToken;
use App\Domain\Integration\Commands\RevokeIntegration;
use App\Domain\Integration\Support\IntegrationRevocationReason;
use App\Http\Controllers\Controller;
use App\Http\Resources\AdminApplicationIntegrationResource;
use App\Http\Resources\ApplicationIntegrationResource;
use App\Models\ApplicationIntegration;
use App\Models\IntegrationClientType;
use App\Models\IntegrationScopeType;
use App\Queries\Integration\GrantableScopesQuery;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use OpenApi\Attributes as OA;

/**
 * UC-I001〜UC-I003: 個人API・MCP連携(docs/25-usecases-integrations-mcp.md)。
 * ClaudeなどのAIアプリはMCPサーバーを経由し、ここで発行したトークンで勤怠管理APIを呼び出す。
 */
#[OA\Tag(name: 'API・MCP連携', description: '個人API・MCP連携の登録・無効化/有効化・削除(削除は内部名では失効=revoke)')]
class IntegrationController extends Controller
{
    /**
     * 全社員の連携一覧(管理者。changeset 20261224-admin-integration-delete)。`active`・`disabled`の連携を所有者つきで返す
     * (`revoked`は返さない)。ページング・応答の形は`DeviceController::index`と同じ(paginate(20))。
     * 並びは最終利用の新しい順(未利用は最後)、同順は接続日の新しい順。
     */
    #[OA\Get(
        path: '/integrations',
        operationId: 'integrations.index',
        summary: '全社員の API・MCP連携一覧を取得する(管理者)',
        description: '権限 integration.manage(global)が必要。有効(active)・無効化中(disabled)の連携を、所有者(owner: id・name・employee_number。所有者が社員でなければnull)つきで返す。削除済み(revoked)は返さない。通常ログインのトークンのみ(ability限定トークンは403)。',
        tags: ['API・MCP連携'],
        parameters: [
            new OA\Parameter(name: 'q', in: 'query', required: false, description: '所有者の氏名・社員番号・連携名の部分一致', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'client_type', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'status', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['active', 'disabled'])),
            new OA\Parameter(name: 'page', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Successful response'),
            new OA\Response(response: 403, description: '権限 integration.manage が無い、または連携トークン(ability限定)'),
        ],
    )]
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->abortUnlessCanManageAllIntegrations($request);

        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:255'],
            'client_type' => ['nullable', Rule::in(IntegrationClientType::values())],
            'status' => ['nullable', Rule::in(['active', 'disabled'])],
        ]);
        $q = trim((string) ($data['q'] ?? ''));

        $integrations = ApplicationIntegration::query()
            ->select('application_integrations.*')
            // 最終利用の正は連携トークンの`last_used_at`(ApplicationIntegrationResourceと同じ)。並べ替えのために結合する。
            ->leftJoin('personal_access_tokens', 'personal_access_tokens.id', '=', 'application_integrations.personal_access_token_id')
            ->whereIn('application_integrations.status', ['active', 'disabled'])
            ->when($data['status'] ?? null, fn ($query, $status) => $query->where('application_integrations.status', $status))
            ->when($data['client_type'] ?? null, fn ($query, $clientType) => $query->where('application_integrations.client_type', $clientType))
            ->when($q !== '', function ($query) use ($q) {
                $like = "%{$q}%";
                $query->where(fn ($match) => $match
                    ->where('application_integrations.client_name', 'like', $like)
                    ->orWhereHas('owner', fn ($owner) => $owner
                        ->where('name', 'like', $like)
                        ->orWhere('employee_number', 'like', $like)));
            })
            ->with(['owner', 'personalAccessToken', 'scopes'])
            ->orderByRaw('personal_access_tokens.last_used_at IS NULL')
            ->orderByDesc('personal_access_tokens.last_used_at')
            ->orderByDesc('application_integrations.created_at')
            ->paginate(20);

        return AdminApplicationIntegrationResource::collection($integrations);
    }

    #[OA\Get(
        path: '/users/me/integrations',
        operationId: 'integrations.indexMine',
        summary: '自分のAPI・MCP連携一覧を取得する',
        description: '削除済み(status=revoked)の連携は返さない(一覧から消える。削除の行・イベントは残る。docs/changesets/20261223-hide-revoked-integrations 決定2)。無効化中(status=disabled)の連携は返す(有効化で戻せる。docs/changesets/20261224-integration-disable-enable-delete 決定8)。削除した連携は再開できず、再接続は新規の連携として作る。',
        tags: ['API・MCP連携'],
        responses: [new OA\Response(response: 200, description: 'Successful response')],
    )]
    public function indexMine(Request $request, IntegrationScopeChangePolicy $policy, ApplicationClientTrustPolicy $trustPolicy): AnonymousResourceCollection
    {
        $integrations = ApplicationIntegration::query()
            ->where('owner_user_id', $request->user()->id)
            // 停止済みは一覧に出さない(20261223-hide-revoked-integrations)。Projectorは行を削除しないので、ここで除外する。
            ->where('status', '!=', 'revoked')
            ->with(['scopes', 'personalAccessToken'])
            ->orderByDesc('created_at')
            ->get();

        $this->annotateClientState($integrations, $policy, $trustPolicy);

        return ApplicationIntegrationResource::collection($integrations);
    }

    #[OA\Get(
        path: '/users/me/integrations/grantable-scopes',
        operationId: 'integrations.grantableScopes',
        summary: '本人が個人トークンに付与できるスコープのキー一覧を取得する',
        description: 'カタログの全スコープのうち、ログイン中の利用者のFeature・Permissionを満たすものだけを返す(`data`はスコープキーの配列)。発行・許可する操作の拡大で422になる判定(McpLinkScopePolicy::accessViolations)と同じ。連携を始める・許可する操作の変更の画面で、付与できないスコープを表示しないために使う(docs/changesets/20261224-hide-ungrantable-scopes)。',
        tags: ['API・MCP連携'],
        responses: [
            new OA\Response(response: 200, description: 'Successful response'),
            new OA\Response(response: 401, description: '未認証'),
        ],
    )]
    public function grantableScopes(Request $request, GrantableScopesQuery $query): JsonResponse
    {
        return response()->json(['data' => $query->forUser($request->user())]);
    }

    /**
     * 本人の連携だけを操作できる(無効化・有効化。削除・再発行の管理者経路とは違い、管理者の代理操作は含めない)。
     * 他人の連携は既存の操作と同じ応答(403・同じメッセージ)。
     */
    private function abortUnlessSelf(Request $request, string $ownerId): void
    {
        abort_unless($ownerId === $request->user()->id, 403, '他の社員の連携を操作する権限がありません。');
    }

    /**
     * 全社員の連携を管理できるか(権限`integration.manage`(global)かつ通常ログインのトークン)。
     * ability限定トークン(連携自身のトークン等)は、所有者が権限を持っていても使わせない(Controller::abortUnlessOwnerOrAdminと同じ方針)。
     */
    private function canManageAllIntegrations(Request $request): bool
    {
        return $this->currentTokenHasFullAccess($request)
            && app(EffectiveAccessResolver::class)->hasGlobalPermission($request->user(), 'integration.manage');
    }

    private function abortUnlessCanManageAllIntegrations(Request $request): void
    {
        abort_unless($this->canManageAllIntegrations($request), 403, '連携を管理する権限がありません。');
    }

    /**
     * 各連携に、`allows_write_scopes`(その連携で更新系の許可する操作を拡大できるか)と`oauth_client`(MCP連携のOAuth2クライアントの状態。
     * 個人トークン・client_idの無い連携はnull)を付ける。記録済みのクライアントの状態は1回のクエリでまとめて引く。
     * 判定は`ApplicationClientTrustPolicy::stateOf`の状態(信頼済みで、ブロックされていない)だけを使う。
     *
     * @param  Collection<int, ApplicationIntegration>  $integrations
     */
    private function annotateClientState(Collection $integrations, IntegrationScopeChangePolicy $policy, ApplicationClientTrustPolicy $trustPolicy): void
    {
        $recorded = $trustPolicy->recordedStates($integrations->pluck('client_id')->filter()->unique()->values()->all());

        foreach ($integrations as $integration) {
            $client = null;
            if ($integration->client_type === IntegrationClientType::MCP_CLIENT && $integration->client_id !== null) {
                // 未記録の旧い連携は予測の状態(自動信頼ルールの評価。リダイレクトURLの記録が無いため空で評価する)。
                $client = $recorded[$integration->client_id]
                    ?? $trustPolicy->stateOf($integration->client_id, [], false, (string) $integration->client_name);
            }

            $integration->setAttribute('allows_write_scopes', $policy->clientMayGrantWrite($integration->client_type, $client));
            $integration->setAttribute('oauth_client', $client?->toArray());
        }
    }

    /**
     * UC-I001: 個人API・MCP連携を登録する。
     */
    #[OA\Post(
        path: '/users/me/integrations',
        operationId: 'integrations.store',
        summary: '個人API・MCP連携を登録する(UC-I001)',
        tags: ['API・MCP連携'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['client_type', 'client_name', 'scopes'], properties: [new OA\Property(property: 'client_type', type: 'string'), new OA\Property(property: 'client_name', type: 'string'), new OA\Property(property: 'purpose', type: 'string', nullable: true), new OA\Property(property: 'scopes', type: 'array', items: new OA\Items(type: 'string'))])),
        responses: [new OA\Response(response: 201, description: 'Created'), new OA\Response(response: 422, description: 'Validation error')],
    )]
    public function store(Request $request, CommandBus $commandBus): JsonResponse
    {
        $data = $request->validate([
            'client_type' => ['required', Rule::in(IntegrationClientType::values())],
            'client_name' => ['required', 'string', 'max:255'],
            'purpose' => ['nullable', 'string'],
            'scopes' => ['required', 'array', 'min:1'],
            'scopes.*' => [Rule::in(IntegrationScopeType::values())],
        ]);

        $result = $commandBus->dispatch(new RegisterIntegration(
            ownerUserId: $request->user()->id,
            clientType: $data['client_type'],
            clientName: $data['client_name'],
            purpose: $data['purpose'] ?? null,
            scopes: $data['scopes'],
            registeredByUserId: $request->user()->id,
        ));

        return response()->json([
            'integration' => new ApplicationIntegrationResource($result['integration']),
            'token' => $result['plainTextToken'],
        ], 201);
    }

    /**
     * UC-I003: アクセストークンを再発行する。
     */
    #[OA\Post(path: '/users/me/integrations/{integration}/reissue', operationId: 'integrations.reissue', summary: 'アクセストークンを再発行する(UC-I003)', tags: ['API・MCP連携'], responses: [new OA\Response(response: 200, description: 'Successful response')])]
    public function reissue(Request $request, ApplicationIntegration $integration, CommandBus $commandBus): JsonResponse
    {
        $this->abortUnlessOwnerOrAdmin($request, $integration->owner_user_id, '他の社員の連携を操作する権限がありません。');

        $result = $commandBus->dispatch(new ReissueIntegrationToken(
            integrationId: $integration->id,
            reissuedByUserId: $request->user()->id,
        ));

        return response()->json([
            'integration' => new ApplicationIntegrationResource($result['integration']),
            'token' => $result['plainTextToken'],
        ]);
    }

    /**
     * 連携の許可する操作(スコープ)を変更する(docs/changesets/20261220-integration-scope-edit 決定5)。
     * 判定順は 404(連携なし)→403(他人・管理者の拡大)→422(停止済み・未知のスコープ・検査違反)。
     */
    #[OA\Patch(
        path: '/users/me/integrations/{integration}/scopes',
        operationId: 'integrations.updateScopes',
        summary: '連携の許可する操作(スコープ)を変更する',
        description: '縮小は本人・管理者とも可。拡大は本人のみ可(管理者は拡大を含む変更を全体403)。新ルートはability限定トークンでは呼べない(連携自身が自分の権限を広げられない)。変更はトークンのabilitiesへすぐ反映され、再発行は不要。差分が無ければ200でイベントを記録しない。',
        tags: ['API・MCP連携'],
        parameters: [new OA\Parameter(name: 'integration', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['scopes'], properties: [new OA\Property(property: 'scopes', type: 'array', items: new OA\Items(type: 'string'))])),
        responses: [
            new OA\Response(response: 200, description: '変更後の連携(data)'),
            new OA\Response(response: 403, description: '他人の連携、または管理者による拡大'),
            new OA\Response(response: 404, description: '連携が無い'),
            new OA\Response(response: 422, description: '停止済み・未知のスコープ・検査違反(項目scopes)'),
        ],
    )]
    public function updateScopes(Request $request, ApplicationIntegration $integration, CommandBus $commandBus, IntegrationScopeChangePolicy $policy, ApplicationClientTrustPolicy $trustPolicy): JsonResponse
    {
        $this->abortUnlessOwnerOrAdmin($request, $integration->owner_user_id, '他の社員の連携を操作する権限がありません。');

        $data = $request->validate([
            'scopes' => ['present', 'array'],
            'scopes.*' => ['string'],
        ]);

        $updated = $commandBus->dispatch(new ChangeIntegrationScopes(
            integrationId: $integration->id,
            scopes: $data['scopes'],
            changedByUserId: $request->user()->id,
        ));

        $this->annotateClientState(new Collection([$updated]), $policy, $trustPolicy);

        return response()->json(['data' => (new ApplicationIntegrationResource($updated))->resolve($request)]);
    }

    /**
     * UC-I003: 連携を無効化する(トークンは残す。無効な間は連携トークンでのAPI呼び出しが403 integration_disabledで拒否される)。
     * 本人のみ(管理者の代理操作は対象外。changeset 20261224 §3)。
     */
    #[OA\Post(
        path: '/users/me/integrations/{integration}/disable',
        operationId: 'integrations.disable',
        summary: '連携を無効化する(有効化で戻せる)',
        description: '本人のみ可。既に無効なら何も記録せず200。削除済みの連携は422。無効化した連携のトークンでのAPI呼び出しは403(error_code=integration_disabled)。',
        tags: ['API・MCP連携'],
        parameters: [new OA\Parameter(name: 'integration', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [
            new OA\Response(response: 200, description: '無効化後の連携(data以外の形は他の連携APIと同じ)'),
            new OA\Response(response: 403, description: '他人の連携'),
            new OA\Response(response: 404, description: '連携が無い'),
            new OA\Response(response: 422, description: '削除済みの連携'),
        ],
    )]
    public function disable(Request $request, ApplicationIntegration $integration, CommandBus $commandBus): ApplicationIntegrationResource
    {
        $this->abortUnlessSelf($request, $integration->owner_user_id);

        $integration = $commandBus->dispatch(new DisableIntegration(
            integrationId: $integration->id,
            disabledByUserId: $request->user()->id,
        ));

        return new ApplicationIntegrationResource($integration);
    }

    /**
     * UC-I003: 無効化した連携を有効に戻す(同じトークンでそのまま使える)。本人のみ。
     */
    #[OA\Post(
        path: '/users/me/integrations/{integration}/enable',
        operationId: 'integrations.enable',
        summary: '無効化した連携を有効化する',
        description: '本人のみ可。既に有効なら何も記録せず200。削除済みの連携は422。トークンは再発行しない。',
        tags: ['API・MCP連携'],
        parameters: [new OA\Parameter(name: 'integration', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [
            new OA\Response(response: 200, description: '有効化後の連携(data以外の形は他の連携APIと同じ)'),
            new OA\Response(response: 403, description: '他人の連携'),
            new OA\Response(response: 404, description: '連携が無い'),
            new OA\Response(response: 422, description: '削除済みの連携'),
        ],
    )]
    public function enable(Request $request, ApplicationIntegration $integration, CommandBus $commandBus): ApplicationIntegrationResource
    {
        $this->abortUnlessSelf($request, $integration->owner_user_id);

        $integration = $commandBus->dispatch(new EnableIntegration(
            integrationId: $integration->id,
            enabledByUserId: $request->user()->id,
        ));

        return new ApplicationIntegrationResource($integration);
    }

    /**
     * UC-I003: 連携を削除する(内部名は失効=revoke。有効・無効化中のどちらからでも可。一覧から消える。元に戻せない)。
     */
    #[OA\Post(path: '/users/me/integrations/{integration}/revoke', operationId: 'integrations.revoke', summary: '連携を削除する(内部名は失効)(UC-I003)', description: '画面の「削除」に対応する。有効・無効化中のどちらからでも可。削除すると一覧から消え、元に戻せない。本人のみ、または権限 integration.manage を持つ管理者(通常ログインのトークンのみ)が他の社員の連携を削除できる。', tags: ['API・MCP連携'], responses: [new OA\Response(response: 200, description: 'Successful response'), new OA\Response(response: 403, description: '他人の連携で、integration.manage が無い')])]
    public function revoke(Request $request, ApplicationIntegration $integration, CommandBus $commandBus): ApplicationIntegrationResource
    {
        // 本人は削除できる。他の社員の連携は権限 integration.manage が必要(administration Featureだけでは削除できない)。
        $isSelf = $integration->owner_user_id === $request->user()->id;
        abort_unless($isSelf || $this->canManageAllIntegrations($request), 403, '他の社員の連携を操作する権限がありません。');

        // 本人の削除は`user`、管理者が他の社員の連携を削除したときは`admin`。
        $integration = $commandBus->dispatch(new RevokeIntegration(
            integrationId: $integration->id,
            revokedByUserId: $request->user()->id,
            reason: $isSelf ? IntegrationRevocationReason::USER : IntegrationRevocationReason::ADMIN,
        ));

        return new ApplicationIntegrationResource($integration);
    }

    /**
     * 管理者が任意の社員の連携を削除する(changeset 20261224-admin-integration-delete)。1回の呼び出し=1つのRevokeIntegration。
     * 理由は常に`admin`。有効・無効化中のどちらからでも可。削除済みへの再実行は冪等(イベントを増やさず204)。
     */
    #[OA\Delete(
        path: '/integrations/{integration}',
        operationId: 'integrations.destroy',
        summary: '連携を削除する(管理者。他の社員の連携も可)',
        description: '権限 integration.manage(global)が必要。有効・無効化中のどちらからでも可。理由は常に admin で記録する。削除済みへの再実行は何もせず204。通常ログインのトークンのみ。',
        tags: ['API・MCP連携'],
        parameters: [new OA\Parameter(name: 'integration', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [
            new OA\Response(response: 204, description: 'No Content'),
            new OA\Response(response: 403, description: '権限 integration.manage が無い、または連携トークン(ability限定)'),
            new OA\Response(response: 404, description: '連携が無い'),
        ],
    )]
    public function destroy(Request $request, ApplicationIntegration $integration, CommandBus $commandBus): Response
    {
        $this->abortUnlessCanManageAllIntegrations($request);

        $commandBus->dispatch(new RevokeIntegration(
            integrationId: $integration->id,
            revokedByUserId: $request->user()->id,
            reason: IntegrationRevocationReason::ADMIN,
        ));

        return response()->noContent();
    }
}
