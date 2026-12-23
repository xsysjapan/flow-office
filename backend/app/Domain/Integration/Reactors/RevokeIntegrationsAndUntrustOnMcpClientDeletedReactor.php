<?php

namespace App\Domain\Integration\Reactors;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\Integration\Commands\RevokeIntegration;
use App\Domain\Integration\Commands\UntrustMcpClient;
use App\Domain\Integration\Events\McpClientDeleted;
use App\Domain\Integration\Support\IntegrationRevocationReason;
use App\Models\ApplicationIntegration;
use Spatie\EventSourcing\EventHandlers\Reactors\Reactor;

/**
 * OAuth2クライアントが削除されたら(`mcp_client.deleted`)、そのclient_idの有効・無効化中の連携を全て削除し
 * (理由`client_deleted`。`RevokeIntegration`を1件ずつ)、認定を解除する(`UntrustMcpClient`。認定が無ければ何もしない)。
 * 同期・1トランザクション(原則15。決定R4)。Integration文脈の自分のテーブルだけを読む。
 *
 * 操作者は削除した管理者。解除には`mcp_client.trust`を要求しない(`viaReactor`。決定R3)。
 * 停止済みの連携は対象外(`status`が`active`・`disabled`だけ)なので、2回目以降は何もしない(冪等)。
 */
class RevokeIntegrationsAndUntrustOnMcpClientDeletedReactor extends Reactor
{
    public function __construct(private readonly CommandBus $commandBus) {}

    public function onMcpClientDeleted(McpClientDeleted $event): void
    {
        $integrations = ApplicationIntegration::query()
            ->where('client_id', $event->clientId)
            ->whereIn('status', ['active', 'disabled'])
            ->orderBy('id')
            ->get();

        foreach ($integrations as $integration) {
            $this->commandBus->dispatch(new RevokeIntegration(
                integrationId: $integration->id,
                revokedByUserId: $event->deletedByUserId,
                reason: IntegrationRevocationReason::CLIENT_DELETED,
            ));
        }

        $this->commandBus->dispatch(new UntrustMcpClient(
            clientId: $event->clientId,
            untrustedByUserId: $event->deletedByUserId,
            viaReactor: true,
        ));
    }
}
