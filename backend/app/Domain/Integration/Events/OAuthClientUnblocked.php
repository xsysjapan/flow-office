<?php

namespace App\Domain\Integration\Events;

use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

/**
 * oauth_client.unblocked。管理者がOAuth2クライアントのブロックを解除した(再接続なしで連携が元に戻る)。
 */
class OAuthClientUnblocked extends ShouldBeStored
{
    public function __construct(
        public readonly string $clientId,
        public readonly string $changedByUserId,
        public readonly string $changedByUserName,
        public readonly ?string $note = null,
    ) {}
}
