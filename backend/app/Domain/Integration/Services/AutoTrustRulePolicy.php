<?php

namespace App\Domain\Integration\Services;

use App\Domain\Integration\Support\McpRefreshTokenPolicy;
use App\Domain\Integration\Support\OAuthClientInitialState;
use App\Domain\Integration\Support\OAuthClientTrustBasis;
use App\Domain\Integration\Support\OAuthRedirectUrl;
use App\Models\OAuthAutoTrustRule;
use Illuminate\Support\Collection;

/**
 * 自動信頼ルールの評価(docs/changesets/20261227-oauth-client-trust 仕様確定事項B.6)。OAuth2クライアントを初めて記録するときの初期状態を決める。
 *
 * - 事前登録のクライアント(mcpの署名クレームverified)は、ルールに関係なく信頼済み(根拠`pre_registered`・リフレッシュトークンの更新方式は毎回更新)。
 * - そうでなく、リダイレクトURLが空でなく、全てのURLに、初期の信頼=信頼済みのルールがあれば信頼済み(根拠`rule`)。
 *   リフレッシュトークンの更新方式は、全てのURLのルールが`reuse`のときだけ`reuse`、それ以外は`rotate`。
 * - それ以外(ルールなし・一部のURLが未信頼のルール・規則に合わないURLを含む)は未信頼(根拠`none`・`rotate`)。
 *
 * 評価(`evaluate`)は、ルール一覧を渡せば何も読まない純粋関数。`initialStateFor`はルールのReadModelを読むだけで、何も書かない
 * (ルールの自動作成は`EnsureAutoTrustRulesOnOAuthClientRecorded`が行う。GETの表示では書かない)。
 */
class AutoTrustRulePolicy
{
    /**
     * @param  array<int, string>  $redirectUris
     */
    public function initialStateFor(array $redirectUris, bool $preRegistered): OAuthClientInitialState
    {
        $ids = [];
        foreach ($redirectUris as $uri) {
            $normalized = OAuthRedirectUrl::normalize($uri);
            if ($normalized !== null) {
                $ids[] = OAuthRedirectUrl::ruleId($normalized);
            }
        }

        $rules = $ids === []
            ? collect()
            : OAuthAutoTrustRule::query()->whereIn('rule_id', array_values(array_unique($ids)))->get()->keyBy('rule_id');

        return self::evaluate($redirectUris, $preRegistered, $rules);
    }

    /**
     * @param  array<int, string>  $redirectUris
     * @param  Collection<string, OAuthAutoTrustRule>  $rulesByRuleId  rule_idをキーにしたルール(評価に関わるURLの分だけで足りる)
     */
    public static function evaluate(array $redirectUris, bool $preRegistered, Collection $rulesByRuleId): OAuthClientInitialState
    {
        $allMatch = $redirectUris !== [];
        /** @var array<string, OAuthAutoTrustRule> $matched */
        $matched = [];

        foreach ($redirectUris as $uri) {
            $normalized = OAuthRedirectUrl::normalize($uri);
            $rule = $normalized === null ? null : $rulesByRuleId->get(OAuthRedirectUrl::ruleId($normalized));

            if ($rule === null || $rule->initial_trusted !== true) {
                $allMatch = false;

                continue;
            }

            $matched[$rule->rule_id] = $rule;
        }

        if ($preRegistered) {
            return new OAuthClientInitialState(true, OAuthClientTrustBasis::PRE_REGISTERED, McpRefreshTokenPolicy::ROTATE, [], [], $allMatch);
        }

        if (! $allMatch) {
            return new OAuthClientInitialState(false, OAuthClientTrustBasis::NONE, McpRefreshTokenPolicy::ROTATE, [], [], false);
        }

        $reuse = collect($matched)->every(fn (OAuthAutoTrustRule $rule) => $rule->initial_refresh_token_policy === McpRefreshTokenPolicy::REUSE);

        return new OAuthClientInitialState(
            true,
            OAuthClientTrustBasis::RULE,
            $reuse ? McpRefreshTokenPolicy::REUSE : McpRefreshTokenPolicy::ROTATE,
            array_keys($matched),
            array_values(array_map(fn (OAuthAutoTrustRule $rule) => ['redirect_url' => (string) $rule->redirect_url, 'label' => (string) $rule->label], $matched)),
            true,
        );
    }
}
