<?php

namespace App\Domain\Integration\Services;

use App\Domain\Integration\Support\ApplicationClientState;
use App\Domain\Integration\Support\OAuthClientTrustBasis;
use App\Models\ApplicationIntegration;
use App\Models\OAuthAutoTrustRule;
use App\Models\OAuthClientState;

/**
 * 管理画面の「OAuth2クライアント」一覧・登録/変更の応答の項目を作る(docs/changesets/20261224-admin-oauth-client-management 決定10・R10・R12)。
 *
 * クライアントの一覧はmcpの内部APIの結果を正とし、backendのOAuth2クライアントの状態(`client_state`。信頼・ブロック・リフレッシュトークンの更新方式。
 * 記録済みはその状態、未記録は自動信頼ルールの評価の予測=`recorded:false`・`rule_match`)と連携数(`integration_count`=
 * `active`・`disabled`の連携でclient_idが一致する件数)を付ける。件数・状態・ルールはまとめて引く(N+1なし)。
 * mcpに無く、backendに連携または記録だけが残るclient_idは孤児(`is_orphan`=true)として出す(削除で掃除できる)。
 */
class OAuthClientDirectory
{
    public function __construct(
        private readonly McpAdminClient $mcp,
        private readonly ApplicationClientTrustPolicy $trustPolicy,
    ) {}

    /**
     * 名前昇順(同名はclient_id順)。ページングなし。mcpに接続できなければMcpAdminException(422)。
     *
     * @return array<int, array<string, mixed>>
     */
    public function list(): array
    {
        $clients = $this->mcp->list();

        $known = [];
        foreach ($clients as $client) {
            $known[(string) $client['client_id']] = true;
        }

        $counts = $this->integrationCounts();
        $recorded = OAuthClientState::query()->get()->keyBy('client_id');
        $integrationNames = $this->integrationNames();
        $rules = OAuthAutoTrustRule::query()->get()->keyBy('rule_id');

        $items = [];
        foreach ($clients as $client) {
            $clientId = (string) $client['client_id'];
            $items[] = $this->item($client, $this->stateOf($client, $recorded->get($clientId), $rules), $counts[$clientId] ?? 0, $recorded->get($clientId));
        }

        // mcpに無く、backendに連携・記録だけが残るclient_id(孤児)。
        $orphanIds = array_unique(array_merge($recorded->keys()->all(), array_keys($counts)));
        foreach ($orphanIds as $clientId) {
            if (isset($known[$clientId])) {
                continue;
            }

            $row = $recorded->get($clientId);
            $name = (string) ($row?->client_name ?? $integrationNames[$clientId] ?? '');
            $state = $row !== null
                ? ApplicationClientTrustPolicy::fromRow($row)
                : $this->trustPolicy->stateOf((string) $clientId, [], false, $name);

            $items[] = [
                'client_id' => (string) $clientId,
                'name' => $name,
                'redirect_uris' => [],
                'is_confidential' => false,
                'token_endpoint_auth_method' => null,
                'registration_type' => 'unknown',
                // mcpに無い孤児は登録の種別が分からない。管理画面の登録の記録があれば admin、無ければ動的登録(dcr)として扱う。
                'registered_via' => $row?->registered_by_user_id !== null ? 'admin' : 'dcr',
                'client_state' => $state->toArray(),
                'integration_count' => $counts[$clientId] ?? 0,
                'created_at' => null,
                'is_orphan' => true,
            ];
        }

        usort($items, fn (array $a, array $b) => [$a['name'], $a['client_id']] <=> [$b['name'], $b['client_id']]);

        return $items;
    }

    /**
     * mcpのクライアント1件(登録・変更の応答)を一覧の項目にする。`client_secret`は含めない(呼び出し側が登録の応答にだけ付ける)。
     *
     * @param  array<string, mixed>  $client
     * @return array<string, mixed>
     */
    public function describe(array $client): array
    {
        $clientId = (string) $client['client_id'];
        $count = ApplicationIntegration::query()
            ->where('client_id', $clientId)
            ->whereIn('status', ['active', 'disabled'])
            ->count();

        $state = $this->trustPolicy->stateOf(
            $clientId,
            array_values((array) ($client['redirect_uris'] ?? [])),
            ($client['registration_type'] ?? null) === 'pre_registered',
            (string) ($client['name'] ?? ''),
        );

        return $this->item($client, $state, $count);
    }

    /**
     * mcpのクライアント1件の状態。記録済みはその状態、未記録は自動信頼ルールの評価の予測(ルールは一覧で1回だけ読む)。
     * 機密かどうかは、mcpの値を正とする。
     *
     * @param  array<string, mixed>  $client
     * @param  \Illuminate\Support\Collection<string, OAuthAutoTrustRule>  $rules
     */
    private function stateOf(array $client, ?OAuthClientState $row, \Illuminate\Support\Collection $rules): ApplicationClientState
    {
        $redirectUris = array_values((array) ($client['redirect_uris'] ?? []));

        if ($row !== null) {
            return $this->withConfidential(ApplicationClientTrustPolicy::fromRow($row), $client);
        }

        $initial = AutoTrustRulePolicy::evaluate($redirectUris, ($client['registration_type'] ?? null) === 'pre_registered', $rules);

        return $this->withConfidential(new ApplicationClientState(
            clientId: (string) $client['client_id'],
            clientName: (string) ($client['name'] ?? ''),
            redirectUris: $redirectUris,
            recorded: false,
            trusted: $initial->trusted,
            trustBasis: $initial->trustBasis,
            ruleSnapshots: $initial->ruleSnapshots,
            blocked: false,
            refreshTokenPolicy: $initial->refreshTokenPolicy,
            ruleMatch: $initial->ruleMatches ? 'matches' : 'no_match',
        ), $client);
    }

    /**
     * 登録の経路。`admin`=管理画面の登録(`oauth_client.registered`がある)、`pre_registered`=mcpの事前登録でregisteredが無いもの(CLI)、
     * `dcr`=mcpの動的登録(`registration_type=dynamic`)。
     *
     * @param  array<string, mixed>  $client
     */
    private function registeredVia(array $client, ?OAuthClientState $row): string
    {
        return self::registeredViaOf($row, isset($client['registration_type']) ? (string) $client['registration_type'] : null);
    }

    /**
     * 登録の経路の算出(一覧と自動信頼ルールの「きっかけのクライアント」で共通)。mcpの`registration_type`が分かればそれを使い、
     * 分からない(mcpを引かない)ときは記録済みの状態から判別する(信頼の根拠が`pre_registered`=事前登録、それ以外=動的登録)。
     */
    public static function registeredViaOf(?OAuthClientState $row, ?string $registrationType = null): string
    {
        if ($row?->registered_by_user_id !== null) {
            return 'admin';
        }

        if ($registrationType !== null) {
            return $registrationType === 'dynamic' ? 'dcr' : 'pre_registered';
        }

        return $row?->trust_basis === OAuthClientTrustBasis::PRE_REGISTERED ? 'pre_registered' : 'dcr';
    }

    /**
     * @param  array<string, mixed>  $client
     */
    private function withConfidential(ApplicationClientState $state, array $client): ApplicationClientState
    {
        return new ApplicationClientState(
            $state->clientId, $state->clientName, $state->redirectUris, $state->recorded, $state->trusted, $state->trustBasis,
            $state->ruleSnapshots, $state->blocked, $state->refreshTokenPolicy, (bool) ($client['is_confidential'] ?? false),
            $state->trustedChangedByName, $state->trustedChangedAt, $state->blockedChangedByName, $state->blockedChangedAt, $state->ruleMatch,
        );
    }

    /**
     * @param  array<string, mixed>  $client
     * @return array<string, mixed>
     */
    private function item(array $client, ApplicationClientState $state, int $integrationCount, ?OAuthClientState $row = null): array
    {
        return [
            'client_id' => (string) $client['client_id'],
            'name' => (string) ($client['name'] ?? ''),
            'redirect_uris' => array_values((array) ($client['redirect_uris'] ?? [])),
            'is_confidential' => (bool) ($client['is_confidential'] ?? false),
            'token_endpoint_auth_method' => (string) $client['token_endpoint_auth_method'],
            'registration_type' => (string) ($client['registration_type'] ?? 'unknown'),
            'registered_via' => $this->registeredVia($client, $row),
            'client_state' => $this->withConfidential($state, $client)->toArray(),
            'integration_count' => $integrationCount,
            'created_at' => isset($client['created_at']) ? (string) $client['created_at'] : null,
            'is_orphan' => false,
        ];
    }

    /**
     * client_idごとの連携数(有効・無効化中のみ)。
     *
     * @return array<string, int>
     */
    private function integrationCounts(): array
    {
        return ApplicationIntegration::query()
            ->whereNotNull('client_id')
            ->whereIn('status', ['active', 'disabled'])
            ->selectRaw('client_id, count(*) as integration_count')
            ->groupBy('client_id')
            ->pluck('integration_count', 'client_id')
            ->map(fn ($count) => (int) $count)
            ->all();
    }

    /**
     * client_idごとの連携の名前(孤児の表示名に使う。最初の連携の名前)。
     *
     * @return array<string, string>
     */
    private function integrationNames(): array
    {
        $names = [];
        $rows = ApplicationIntegration::query()
            ->whereNotNull('client_id')
            ->whereIn('status', ['active', 'disabled'])
            ->orderBy('id')
            ->get(['client_id', 'client_name']);

        foreach ($rows as $row) {
            $names[(string) $row->client_id] ??= (string) $row->client_name;
        }

        return $names;
    }
}
