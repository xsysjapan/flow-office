<?php

namespace App\Domain\Integration\Events;

use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

/**
 * oauth_auto_trust_rule.deleted。管理者が自動信頼ルールを削除した。すでに記録されたOAuth2クライアントには影響しない。
 * 同じURLを次に認識したときは、未信頼のルールが自動作成される。
 */
class OAuthAutoTrustRuleDeleted extends ShouldBeStored
{
    public function __construct(
        public readonly string $ruleId,
        public readonly string $redirectUrl,
        public readonly string $deletedByUserId,
        public readonly string $deletedByUserName,
    ) {}
}
