<?php

namespace App\Domain\Integration\Events;

use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

/**
 * oauth_client.blocked。管理者がOAuth2クライアントをブロックした(信頼とは別の軸。連携の無効化・削除とも別)。
 * ブロック中は、新しい許可を拒否し、既存の連携の呼び出しを403(`client_blocked`)で止める。トークンは失効させない。
 */
class OAuthClientBlocked extends ShouldBeStored
{
    public function __construct(
        public readonly string $clientId,
        public readonly string $changedByUserId,
        public readonly string $changedByUserName,
        public readonly ?string $note = null,
    ) {}
}
