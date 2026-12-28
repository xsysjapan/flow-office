<?php

namespace App\Domain\Integration\Events;

use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

/**
 * oauth_client.registered。管理者がOAuth2クライアント(公開・機密)を登録した(docs/changesets/20261224-admin-oauth-client-management)。
 * 集約の単位はmcpが発番した`client_id`(aggregateRootUuid())。
 *
 * クライアントシークレットは含めない(登録直後のレスポンスだけに返す。イベント・stored_events・ログに残さない)。
 * `trusted`は登録時の信頼(信頼のチェック。真なら信頼の根拠は`admin_registered`)。`refreshTokenPolicy`は登録時のリフレッシュトークンの更新方式。
 */
class OAuthClientRegistered extends ShouldBeStored
{
    /**
     * @param  array<int, string>  $redirectUris
     */
    public function __construct(
        public readonly string $clientId,
        public readonly string $clientName,
        public readonly array $redirectUris,
        public readonly bool $isConfidential,
        public readonly bool $trusted,
        public readonly string $refreshTokenPolicy,
        public readonly string $registeredByUserId,
        public readonly string $registeredByUserName,
        public readonly string $registeredAt,
    ) {}
}
