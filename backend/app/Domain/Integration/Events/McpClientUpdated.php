<?php

namespace App\Domain\Integration\Events;

use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

/**
 * mcp_client.updated。管理者がOAuth2クライアントの名前・redirect URIを変えた(種別・シークレットは変えられない)。
 * 認定のスナップショット(`mcp_trusted_clients`の名前・接続先)は追随させない(認定時点の値)。
 */
class McpClientUpdated extends ShouldBeStored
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
