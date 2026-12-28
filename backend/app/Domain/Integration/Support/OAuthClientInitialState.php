<?php

namespace App\Domain\Integration\Support;

/**
 * 自動信頼ルールの評価結果(`AutoTrustRulePolicy`)。OAuth2クライアントを初めて記録するときの初期状態。
 * `ruleMatches`は、事前登録かどうかに関係なく「全てのリダイレクトURLに初期の信頼=信頼済みのルールがある」か(画面の表示用)。
 */
final class OAuthClientInitialState
{
    /**
     * @param  array<int, string>  $ruleIds
     * @param  array<int, array{redirect_url: string, label: string}>  $ruleSnapshots
     */
    public function __construct(
        public readonly bool $trusted,
        public readonly string $trustBasis,
        public readonly string $refreshTokenPolicy,
        public readonly array $ruleIds,
        public readonly array $ruleSnapshots,
        public readonly bool $ruleMatches,
    ) {}
}
