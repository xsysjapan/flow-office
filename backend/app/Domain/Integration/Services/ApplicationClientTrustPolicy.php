<?php

namespace App\Domain\Integration\Services;

use App\Domain\Integration\Support\ApplicationClientState;
use App\Models\OAuthClientState;

/**
 * OAuth2クライアントの状態(信頼・ブロック・リフレッシュトークンの更新方式)の唯一の判定(docs/changesets/20261227-oauth-client-trust 仕様確定事項C.7)。
 *
 * 記録済みのクライアントは、`oauth_client_states`のその状態。未記録のクライアントは、自動信頼ルールの評価結果(`AutoTrustRulePolicy`。
 * 表示用の予測。`recorded=false`)。許可画面の表示・許可(`McpLinkScopePolicy`)・許可する操作の拡大(`IntegrationScopeChangePolicy`)・
 * 管理画面の「信頼」列は、この判定だけを使う。mcpの署名クレーム`verified`は、事前登録の判定(`preRegistered`。初回の記録の入力)にだけ使う。
 */
class ApplicationClientTrustPolicy
{
    /** ブロック・自動信頼ルールの管理・管理者の全クライアント操作に必要な権限(全社の管理権限。管理者ロールだけに付与する)。 */
    public const PERMISSION = 'oauth_client.trust';

    public function __construct(private readonly AutoTrustRulePolicy $rules) {}

    /**
     * @param  array<int, string>  $redirectUris  未記録のときの評価に使う(署名の`redirect_uris`・連携の記録)
     */
    public function stateOf(string $clientId, array $redirectUris, bool $preRegistered, ?string $clientName = null): ApplicationClientState
    {
        $row = OAuthClientState::query()->find($clientId);
        if ($row !== null) {
            return self::fromRow($row);
        }

        $initial = $this->rules->initialStateFor($redirectUris, $preRegistered);

        return new ApplicationClientState(
            clientId: $clientId,
            clientName: $clientName ?? '',
            redirectUris: array_values($redirectUris),
            recorded: false,
            trusted: $initial->trusted,
            trustBasis: $initial->trustBasis,
            ruleSnapshots: $initial->ruleSnapshots,
            blocked: false,
            refreshTokenPolicy: $initial->refreshTokenPolicy,
            ruleMatch: $initial->ruleMatches ? 'matches' : 'no_match',
        );
    }

    /**
     * 記録済みのクライアントの状態だけを、まとめて1回のクエリで引く(連携一覧・管理画面の一覧用)。
     *
     * @param  array<int, string>  $clientIds
     * @return array<string, ApplicationClientState> client_idをキーにした記録済みの状態(未記録は含まない)
     */
    public function recordedStates(array $clientIds): array
    {
        if ($clientIds === []) {
            return [];
        }

        $states = [];
        foreach (OAuthClientState::query()->whereIn('client_id', $clientIds)->get() as $row) {
            $states[$row->client_id] = self::fromRow($row);
        }

        return $states;
    }

    public static function fromRow(OAuthClientState $row): ApplicationClientState
    {
        return new ApplicationClientState(
            clientId: $row->client_id,
            clientName: (string) $row->client_name,
            redirectUris: array_values((array) $row->redirect_uris),
            recorded: true,
            trusted: (bool) $row->trusted,
            trustBasis: (string) $row->trust_basis,
            ruleSnapshots: array_values((array) $row->rule_snapshots),
            blocked: (bool) $row->blocked,
            refreshTokenPolicy: (string) $row->refresh_token_policy,
            isConfidential: $row->is_confidential,
            trustedChangedByName: $row->trusted_changed_by_user_name,
            trustedChangedAt: $row->trusted_changed_at,
            blockedChangedByName: $row->blocked_changed_by_user_name,
            blockedChangedAt: $row->blocked_changed_at,
        );
    }
}
