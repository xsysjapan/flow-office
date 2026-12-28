<?php

namespace App\Domain\Integration\Events;

use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

/**
 * oauth_client.deleted。管理者がOAuth2クライアントを削除した(mcp側のトークン・クライアントは削除済み)。
 * `clientName`は分かっている最後の名前(不明なら空文字)。
 * `RevokeIntegrationsOnOAuthClientDeletedReactor`が、そのclient_idの有効・無効化中の連携を削除する(同期)。
 */
class OAuthClientDeleted extends ShouldBeStored
{
    public function __construct(
        public readonly string $clientId,
        public readonly string $clientName,
        public readonly string $deletedByUserId,
    ) {}
}
