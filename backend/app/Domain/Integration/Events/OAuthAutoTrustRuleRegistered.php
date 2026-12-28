<?php

namespace App\Domain\Integration\Events;

use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

/**
 * oauth_auto_trust_rule.registered。自動信頼ルール(リダイレクトURLごとの初期設定)が登録された。
 * 集約の単位は正規化したURLのUUIDv5(aggregateRootUuid()=ruleId)。`source`は`admin`(管理者の登録)・`auto`(新しいURLの自動作成。
 * 初期の信頼=未信頼・リフレッシュトークンの更新方式=毎回更新・createdByなし)・`migrated`(移行)。`firstClientId`は自動作成のきっかけのOAuth2クライアント。
 */
class OAuthAutoTrustRuleRegistered extends ShouldBeStored
{
    public function __construct(
        public readonly string $ruleId,
        public readonly string $redirectUrl,
        public readonly string $label,
        public readonly bool $initialTrusted,
        public readonly string $initialRefreshTokenPolicy,
        public readonly string $source,
        public readonly ?string $createdByUserId = null,
        public readonly ?string $createdByUserName = null,
        public readonly ?string $firstClientId = null,
    ) {}
}
