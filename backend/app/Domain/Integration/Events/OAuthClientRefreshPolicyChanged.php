<?php

namespace App\Domain\Integration\Events;

use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

/**
 * oauth_client.refresh_policy_changed。OAuth2クライアントのリフレッシュトークンの更新方式を変えた(`rotate`=毎回更新・`reuse`=固定)。
 * 変更は次の更新から効く(`RefreshTokenPolicyResolver`が毎回クライアントの値から導出する)。
 */
class OAuthClientRefreshPolicyChanged extends ShouldBeStored
{
    public function __construct(
        public readonly string $clientId,
        public readonly string $previousRefreshTokenPolicy,
        public readonly string $refreshTokenPolicy,
        public readonly string $changedByUserId,
        public readonly string $changedByUserName,
    ) {}
}
