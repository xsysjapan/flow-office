<?php

namespace App\Domain\Integration\Events;

use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

/**
 * oauth_client.updated。管理者がOAuth2クライアントの名前・redirect URIを変えた(種別・シークレットは変えられない)。
 * 信頼・ブロック・リフレッシュトークンの更新方式は変わらない(ReadModelの名前・redirect_urisだけ変わる)。
 */
class OAuthClientUpdated extends ShouldBeStored
{
    /**
     * @param  array<int, string>  $redirectUris
     */
    public function __construct(
        public readonly string $clientId,
        public readonly string $clientName,
        public readonly array $redirectUris,
        public readonly string $updatedByUserId,
    ) {}
}
