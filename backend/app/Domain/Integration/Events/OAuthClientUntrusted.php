<?php

namespace App\Domain\Integration\Events;

use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

/**
 * oauth_client.untrusted。OAuth2クライアントの信頼を解除した(利用者・管理者の操作。`trustBasis`は`manual`。移行では`migrated`)。
 * 既存の連携は止まらない(新しい許可・許可する操作の拡大に更新系を許可しなくなる)。
 */
class OAuthClientUntrusted extends ShouldBeStored
{
    public function __construct(
        public readonly string $clientId,
        public readonly string $trustBasis,
        public readonly string $changedByUserId,
        public readonly string $changedByUserName,
    ) {}
}
