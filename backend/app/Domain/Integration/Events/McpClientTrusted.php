<?php

namespace App\Domain\Integration\Events;

use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

/**
 * mcp_client.trusted。管理者が組織としてMCPクライアントを認定した(docs/25 UC-I005)。
 * 集約の単位はMCPクライアントの`client_id`(aggregateRootUuid())。McpClientTrustProjectorが
 * `mcp_trusted_clients`へ書く(他の文脈のテーブルを読まない。名前・ホストはイベントが持つ)。
 */
class McpClientTrusted extends ShouldBeStored
{
    public function __construct(
        public readonly string $clientId,
        public readonly string $clientName,
        public readonly string $redirectHost,
        public readonly string $trustedByUserId,
        public readonly string $trustedByUserName,
        /**
         * 認定したクライアントのリダイレクトURI(署名のredirect_uris)。null=旧イベント(記録なし。接続先を作らない)。
         *
         * @var array<int, string>|null
         */
        public readonly ?array $redirectUris = null,
    ) {}
}
