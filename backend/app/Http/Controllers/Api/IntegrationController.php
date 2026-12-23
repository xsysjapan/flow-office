<?php

namespace App\Http\Controllers\Api;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\Integration\Services\IntegrationScopeChangePolicy;
use App\Domain\Integration\Commands\ChangeIntegrationScopes;
use App\Domain\Integration\Commands\DisableIntegration;
use App\Domain\Integration\Commands\EnableIntegration;
use App\Domain\Integration\Commands\RegisterIntegration;
use App\Domain\Integration\Commands\ReissueIntegrationToken;
use App\Domain\Integration\Commands\RevokeIntegration;
use App\Domain\Integration\Support\IntegrationRevocationReason;
use App\Http\Controllers\Controller;
use App\Http\Resources\ApplicationIntegrationResource;
use App\Models\ApplicationIntegration;
use App\Models\IntegrationClientType;
use App\Models\IntegrationScopeType;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;
use OpenApi\Attributes as OA;

/**
 * UC-I001〜UC-I003: 個人API・MCP連携(docs/25-usecases-integrations-mcp.md)。
 * ClaudeなどのAIアプリはMCPサーバーを経由し、ここで発行したトークンで勤怠管理APIを呼び出す。
 */
#[OA\Tag(name: 'API・MCP連携', description: '個人API・MCP連携の登録・無効化/有効化・削除(削除は内部名では失効=revoke)')]
class IntegrationController extends Controller
{
    #[OA\Get(
        path: '/users/me/integrations',
        operationId: 'integrations.indexMine',
        summary: '自分のAPI・MCP連携一覧を取得する',
        description: '削除済み(status=revoked)の連携は返さない(一覧から消える。削除の行・イベントは残る。docs/changesets/20261223-hide-revoked-integrations 決定2)。無効化中(status=disabled)の連携は返す(有効化で戻せる。docs/changesets/20261224-integration-disable-enable-delete 決定8)。削除した連携は再開できず、再接続は新規の連携として作る。',
        tags: ['API・MCP連携'],
        responses: [new OA\Response(response: 200, description: 'Successful response')],
    )]
    public function indexMine(Request $request, IntegrationScopeChangePolicy $policy): AnonymousResourceCollection
    {
        $integrations = ApplicationIntegration::query()
            ->where('owner_user_id', $request->user()->id)
            // 停止済みは一覧に出さない(20261223-hide-revoked-integrations)。Projectorは行を削除しないので、ここで除外する。
            ->where('status', '!=', 'revoked')
            ->with(['scopes', 'personalAccessToken'])
            ->orderByDesc('created_at')
            ->get();

        $this->annotateCanGrantWrite($integrations, $policy);

        return ApplicationIntegrationResource::collection($integrations);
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
     * 各連携に`allows_write_scopes`(その連携で更新系の許可する操作を拡大できるか)を付ける。組織認定のclient_idは1回のクエリで引く。
     *
     * @param  Collection<int, ApplicationIntegration>  $integrations
     */
    private function annotateCanGrantWrite(Collection $integrations, IntegrationScopeChangePolicy $policy): void
    {
        $certified = $policy->certifiedClientIds($integrations->pluck('client_id')->filter()->unique()->values()->all());

        foreach ($integrations as $integration) {
            $integration->setAttribute('allows_write_scopes', $policy->clientMayGrantWrite(
                $integration->client_type,
                $integration->is_client_verified,
                $integration->client_id,
                in_array($integration->client_id, $certified, true),
            ));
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
    public function updateScopes(Request $request, ApplicationIntegration $integration, CommandBus $commandBus, IntegrationScopeChangePolicy $policy): JsonResponse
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

        $this->annotateCanGrantWrite(new Collection([$updated]), $policy);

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
    #[OA\Post(path: '/users/me/integrations/{integration}/revoke', operationId: 'integrations.revoke', summary: '連携を削除する(内部名は失効)(UC-I003)', description: '画面の「削除」に対応する。有効・無効化中のどちらからでも可。削除すると一覧から消え、元に戻せない。', tags: ['API・MCP連携'], responses: [new OA\Response(response: 200, description: 'Successful response')])]
    public function revoke(Request $request, ApplicationIntegration $integration, CommandBus $commandBus): ApplicationIntegrationResource
    {
        $this->abortUnlessOwnerOrAdmin($request, $integration->owner_user_id, '他の社員の連携を操作する権限がありません。');

        // 本人の停止は`user`、管理者が他の社員の連携を止めたときは`admin`(abortUnlessOwnerOrAdminで管理者に限られる)。
        $isSelf = $integration->owner_user_id === $request->user()->id;
        $integration = $commandBus->dispatch(new RevokeIntegration(
            integrationId: $integration->id,
            revokedByUserId: $request->user()->id,
            reason: $isSelf ? IntegrationRevocationReason::USER : IntegrationRevocationReason::ADMIN,
        ));

        return new ApplicationIntegrationResource($integration);
    }
}
