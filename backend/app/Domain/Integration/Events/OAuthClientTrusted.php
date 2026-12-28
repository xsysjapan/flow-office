<?php

namespace App\Domain\Integration\Events;

use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

/**
 * oauth_client.trusted。OAuth2クライアントが信頼済みになった(利用者・管理者の操作。`trustBasis`は`manual`。移行では`migrated`)。
 * 信頼した人の氏名は、画面・監査ログに出すためイベントが持つ。
 */
class OAuthClientTrusted extends ShouldBeStored
{
    public function __construct(
        public readonly string $clientId,
        public readonly string $trustBasis,
        public readonly string $changedByUserId,
        public readonly string $changedByUserName,
    ) {}
}
