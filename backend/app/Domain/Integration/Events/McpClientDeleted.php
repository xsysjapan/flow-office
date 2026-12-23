<?php

namespace App\Domain\Integration\Events;

use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

/**
 * mcp_client.deleted。管理者がOAuth2クライアントを削除した(mcp側のトークン・クライアントは削除済み)。
 * `clientName`は分かっている最後の名前(不明なら空文字)。
 * `RevokeIntegrationsAndUntrustOnMcpClientDeletedReactor`が、そのclient_idの有効・無効化中の連携を削除し、認定を解除する(同期)。
 */
class McpClientDeleted extends ShouldBeStored
{
    public function __construct(
        public readonly string $clientId,
        public readonly string $clientName,
        public readonly string $deletedByUserId,
    ) {}
}
