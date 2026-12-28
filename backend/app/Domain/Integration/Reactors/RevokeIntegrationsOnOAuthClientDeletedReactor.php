<?php

namespace App\Domain\Integration\Reactors;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\Integration\Commands\RevokeIntegration;
use App\Domain\Integration\Events\OAuthClientDeleted;
use App\Domain\Integration\Support\IntegrationRevocationReason;
use App\Models\ApplicationIntegration;
use Spatie\EventSourcing\EventHandlers\Reactors\Reactor;

/**
 * OAuth2クライアントが削除されたら(`oauth_client.deleted`)、そのclient_idの有効・無効化中の連携を全て削除する
 * (理由`client_deleted`。`RevokeIntegration`を1件ずつ)。信頼・ブロックの状態の行は、Projectorが消す。
 * 同期・1トランザクション(原則15。決定R4)。Integration文脈の自分のテーブルだけを読む。
 *
 * 操作者は削除した管理者。停止済みの連携は対象外(`status`が`active`・`disabled`だけ)なので、2回目以降は何もしない(冪等)。
 */
class RevokeIntegrationsOnOAuthClientDeletedReactor extends Reactor
{
    public function __construct(private readonly CommandBus $commandBus) {}

    public function onOAuthClientDeleted(OAuthClientDeleted $event): void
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
    }
}
