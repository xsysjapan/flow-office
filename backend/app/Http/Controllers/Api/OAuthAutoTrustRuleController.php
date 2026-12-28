<?php

namespace App\Http\Controllers\Api;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\Integration\Commands\ChangeOAuthAutoTrustRuleInitialState;
use App\Domain\Integration\Commands\DeleteOAuthAutoTrustRule;
use App\Domain\Integration\Commands\RegisterOAuthAutoTrustRule;
use App\Domain\Integration\Services\OAuthClientDirectory;
use App\Domain\Integration\Support\McpRefreshTokenPolicy;
use App\Domain\Integration\Support\OAuthRedirectUrl;
use App\Http\Controllers\Controller;
use App\Models\OAuthAutoTrustRule;
use App\Models\OAuthClientState;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use OpenApi\Attributes as OA;

/**
 * 管理画面「OAuth2クライアント」の自動信頼ルール(リダイレクトURL(完全一致)ごとの初期設定)の管理API
 * (docs/changesets/20261227-oauth-client-trust 仕様確定事項B・論点2)。一覧は`oauth_client.manage`、登録・初期設定の変更・削除は全社(global)の
 * `oauth_client.trust`(ルートで判定)。新しいリダイレクトURLの未信頼のルールは、システムが自動作成する(`EnsureAutoTrustRulesOnOAuthClientRecorded`)。
 * ルールの登録・変更・削除は、すでに記録されたOAuth2クライアントに影響しない。1回の呼び出しで1つのCommandを発行する(原則17)。
 */
#[OA\Tag(name: 'OAuth2クライアント', description: 'OAuth2クライアントの信頼・リフレッシュトークンの更新方式(ログイン済みの全ユーザー。自分が関わるクライアントに限る)')]
class OAuthAutoTrustRuleController extends Controller
{
    #[OA\Get(
        path: '/admin/oauth-auto-trust-rules',
        operationId: 'admin.oauthAutoTrustRules.index',
        summary: '自動信頼ルールの一覧(権限 oauth_client.manage)',
        description: '登録の古い順。client_count=そのリダイレクトURLを持つ、記録済みのOAuth2クライアントの数。source=admin(管理者の登録)・auto(新しいURLの自動作成)・migrated(移行)。first_client=自動作成のきっかけのクライアント({client_id, name, registered_via(admin/pre_registered/dcr)})。管理者の登録・移行のルール、記録が見つからないクライアントはnull。',
        tags: ['OAuth2クライアント'],
        responses: [new OA\Response(response: 200, description: 'data: ルールの配列(rule_id・redirect_url・label・initial_trusted・initial_refresh_token_policy・source・created_by_user_name・created_at・client_count・first_client)')],
    )]
    public function index(): JsonResponse
    {
        $counts = $this->clientCounts();
        $rows = OAuthAutoTrustRule::query()->orderBy('created_at')->orderBy('rule_id')->get();

        $clients = $this->firstClients($rows->pluck('first_client_id')->filter()->unique()->all());

        return response()->json(['data' => $rows->map(fn (OAuthAutoTrustRule $row) => $this->present($row, $counts[$row->rule_id] ?? 0, $clients))->values()]);
    }

    #[OA\Post(
        path: '/admin/oauth-auto-trust-rules',
        operationId: 'admin.oauthAutoTrustRules.store',
        summary: '自動信頼ルールを登録する(権限 oauth_client.trust)',
        description: 'URLは https(localhost・127.0.0.1 の http は可)・クエリ・フラグメント・ワイルドカードなし・2048字以内で、完全一致で判定する。すでにあるURL(自動作成を含む)は422(一覧で初期設定を変える)。initial_trusted の既定は true、initial_refresh_token_policy の既定は rotate。',
        tags: ['OAuth2クライアント'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['redirect_url', 'label'], properties: [
            new OA\Property(property: 'redirect_url', type: 'string'),
            new OA\Property(property: 'label', type: 'string', description: '管理用の名前(メモ)'),
            new OA\Property(property: 'initial_trusted', type: 'boolean', description: '既定 true'),
            new OA\Property(property: 'initial_refresh_token_policy', type: 'string', enum: ['rotate', 'reuse'], description: '既定 rotate'),
        ])),
        responses: [
            new OA\Response(response: 201, description: '登録した(data)'),
            new OA\Response(response: 403, description: '権限 oauth_client.trust が無い'),
            new OA\Response(response: 422, description: 'URLの規則違反・すでにあるURL・入力の検証エラー'),
        ],
    )]
    public function store(Request $request, CommandBus $commandBus): JsonResponse
    {
        $data = $request->validate([
            'redirect_url' => ['required', 'string', 'max:2048'],
            'label' => ['required', 'string', 'max:255'],
            'initial_trusted' => ['sometimes', 'boolean'],
            'initial_refresh_token_policy' => ['sometimes', 'string', 'in:'.implode(',', McpRefreshTokenPolicy::values())],
        ]);

        $ruleId = $commandBus->dispatch(new RegisterOAuthAutoTrustRule(
            redirectUrl: $data['redirect_url'],
            label: $data['label'],
            initialTrusted: (bool) ($data['initial_trusted'] ?? true),
            initialRefreshTokenPolicy: $data['initial_refresh_token_policy'] ?? McpRefreshTokenPolicy::ROTATE,
            createdByUserId: $request->user()->id,
        ));

        return response()->json(['data' => $this->presentById($ruleId)], 201);
    }

    #[OA\Patch(
        path: '/admin/oauth-auto-trust-rules/{ruleId}',
        operationId: 'admin.oauthAutoTrustRules.update',
        summary: '自動信頼ルールの初期設定を変える(権限 oauth_client.trust)',
        description: '以後そのURLで新しく記録されるOAuth2クライアントに効く。すでに記録されたクライアントには影響しない。同じ値なら何もせず200。ルールが無ければ404。',
        tags: ['OAuth2クライアント'],
        parameters: [new OA\Parameter(name: 'ruleId', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(properties: [
            new OA\Property(property: 'initial_trusted', type: 'boolean'),
            new OA\Property(property: 'initial_refresh_token_policy', type: 'string', enum: ['rotate', 'reuse']),
        ])),
        responses: [
            new OA\Response(response: 200, description: '変更後(data)'),
            new OA\Response(response: 403, description: '権限 oauth_client.trust が無い'),
            new OA\Response(response: 404, description: 'ルールが無い'),
            new OA\Response(response: 422, description: '入力の検証エラー'),
        ],
    )]
    public function update(Request $request, string $ruleId, CommandBus $commandBus): JsonResponse
    {
        OAuthAutoTrustRule::query()->findOrFail($ruleId);
        $data = $request->validate([
            'initial_trusted' => ['sometimes', 'boolean'],
            'initial_refresh_token_policy' => ['sometimes', 'string', 'in:'.implode(',', McpRefreshTokenPolicy::values())],
        ]);

        $commandBus->dispatch(new ChangeOAuthAutoTrustRuleInitialState(
            ruleId: $ruleId,
            initialTrusted: array_key_exists('initial_trusted', $data) ? (bool) $data['initial_trusted'] : null,
            initialRefreshTokenPolicy: $data['initial_refresh_token_policy'] ?? null,
            changedByUserId: $request->user()->id,
        ));

        return response()->json(['data' => $this->presentById($ruleId)]);
    }

    #[OA\Delete(
        path: '/admin/oauth-auto-trust-rules/{ruleId}',
        operationId: 'admin.oauthAutoTrustRules.destroy',
        summary: '自動信頼ルールを削除する(権限 oauth_client.trust)',
        description: 'すでに記録されたOAuth2クライアントには影響しない。同じURLを次に認識したときは、未信頼のルールが自動作成される。ルールが無ければ404。',
        tags: ['OAuth2クライアント'],
        parameters: [new OA\Parameter(name: 'ruleId', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 204, description: '削除した'),
            new OA\Response(response: 403, description: '権限 oauth_client.trust が無い'),
            new OA\Response(response: 404, description: 'ルールが無い'),
        ],
    )]
    public function destroy(Request $request, string $ruleId, CommandBus $commandBus): Response
    {
        OAuthAutoTrustRule::query()->findOrFail($ruleId);

        $commandBus->dispatch(new DeleteOAuthAutoTrustRule($ruleId, $request->user()->id));

        return response()->noContent();
    }

    /**
     * ルールのキーごとの、記録済みOAuth2クライアントの数(クライアントのリダイレクトURLを正規化して数える。同じクライアントの重複は1回)。
     *
     * @return array<string, int>
     */
    private function clientCounts(): array
    {
        $counts = [];
        foreach (OAuthClientState::query()->get(['client_id', 'redirect_uris']) as $client) {
            $ruleIds = [];
            foreach ((array) $client->redirect_uris as $uri) {
                $normalized = OAuthRedirectUrl::normalize((string) $uri);
                if ($normalized !== null) {
                    $ruleIds[OAuthRedirectUrl::ruleId($normalized)] = true;
                }
            }
            foreach (array_keys($ruleIds) as $ruleId) {
                $counts[$ruleId] = ($counts[$ruleId] ?? 0) + 1;
            }
        }

        return $counts;
    }

    private function presentById(string $ruleId): array
    {
        $row = OAuthAutoTrustRule::query()->findOrFail($ruleId);

        return $this->present($row, $this->clientCounts()[$ruleId] ?? 0, $this->firstClients(array_filter([$row->first_client_id])));
    }

    /**
     * きっかけのクライアント(client_id)ごとの記録済みの状態(まとめて1回で引く)。
     *
     * @param  array<int, string>  $clientIds
     * @return \Illuminate\Support\Collection<string, OAuthClientState>
     */
    private function firstClients(array $clientIds): \Illuminate\Support\Collection
    {
        if ($clientIds === []) {
            return collect();
        }

        return OAuthClientState::query()->whereIn('client_id', $clientIds)->get()->keyBy('client_id');
    }

    /**
     * @param  \Illuminate\Support\Collection<string, OAuthClientState>  $clients
     * @return array<string, mixed>
     */
    private function present(OAuthAutoTrustRule $row, int $clientCount, \Illuminate\Support\Collection $clients): array
    {
        $first = $row->first_client_id !== null ? $clients->get($row->first_client_id) : null;

        return [
            'first_client' => $first === null ? null : [
                'client_id' => $first->client_id,
                'name' => $first->client_name,
                'registered_via' => OAuthClientDirectory::registeredViaOf($first),
            ],
            'rule_id' => $row->rule_id,
            'redirect_url' => $row->redirect_url,
            'label' => $row->label,
            'initial_trusted' => (bool) $row->initial_trusted,
            'initial_refresh_token_policy' => $row->initial_refresh_token_policy,
            'source' => $row->source,
            'created_by_user_name' => $row->created_by_user_name,
            'created_at' => $row->created_at?->toIso8601String(),
            'client_count' => $clientCount,
        ];
    }
}
