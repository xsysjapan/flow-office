<?php

namespace App\Domain\Integration\Events;

use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

/**
 * oauth_auto_trust_rule.initial_state_changed。管理者が自動信頼ルールの初期設定(初期の信頼・初期のリフレッシュトークンの更新方式)を変えた。
 * 以後そのURLで新しく記録されるOAuth2クライアントに効く。すでに記録されたクライアントには影響しない。
 */
class OAuthAutoTrustRuleInitialStateChanged extends ShouldBeStored
{
    public function __construct(
        public readonly string $ruleId,
        public readonly bool $previousInitialTrusted,
        public readonly string $previousInitialRefreshTokenPolicy,
        public readonly bool $initialTrusted,
        public readonly string $initialRefreshTokenPolicy,
        public readonly string $changedByUserId,
        public readonly string $changedByUserName,
    ) {}
}
