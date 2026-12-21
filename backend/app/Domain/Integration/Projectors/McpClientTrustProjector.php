<?php

namespace App\Domain\Integration\Projectors;

use App\Domain\Integration\Events\McpClientTrusted;
use App\Domain\Integration\Events\McpClientUntrusted;
use App\Models\McpTrustedClient;
use Spatie\EventSourcing\EventHandlers\Projectors\Projector;

/**
 * mcp_client.trusted / untrusted から`mcp_trusted_clients`(認定中のMCPクライアントの一覧)を作る。
 * 行のキーは`client_id`。`trusted_at`はイベントの発生日時(再生しても同じ値になる)。
 */
class McpClientTrustProjector extends Projector
{
    public function onMcpClientTrusted(McpClientTrusted $event): void
    {
        McpTrustedClient::query()->updateOrCreate(
            ['client_id' => $event->clientId],
            [
                'client_name' => $event->clientName,
                'redirect_host' => $event->redirectHost,
                'trusted_by_user_id' => $event->trustedByUserId,
                'trusted_by_user_name' => $event->trustedByUserName,
                'trusted_at' => $event->createdAt(),
            ],
        );
    }

    public function onMcpClientUntrusted(McpClientUntrusted $event): void
    {
        McpTrustedClient::query()->whereKey($event->clientId)->delete();
    }
}
