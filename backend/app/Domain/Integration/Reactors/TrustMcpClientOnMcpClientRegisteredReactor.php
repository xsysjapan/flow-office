<?php

namespace App\Domain\Integration\Reactors;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\Integration\Commands\TrustMcpClient;
use App\Domain\Integration\Events\McpClientRegistered;
use Spatie\EventSourcing\EventHandlers\Reactors\Reactor;

/**
 * 管理者がOAuth2クライアントを登録するとき「認定アプリにする」を選んでいたら(`mcp_client.registered`の`certify`)、
 * 既存の`TrustMcpClient`で組織として認定する(原則15・17。同期・1トランザクション。決定R3)。
 *
 * 登録者(`registeredByUserId`)を認定の操作主体にする。登録者が`mcp_client.trust`を失っていれば、認定が失敗して登録ごと巻き戻る
 * (登録は実行前に検査しているので通常は起きない)。認定済みなら何もしない(冪等)。
 * 認定名・接続先は登録時点の値(redirect URIの先頭のホスト)。
 */
class TrustMcpClientOnMcpClientRegisteredReactor extends Reactor
{
    public function __construct(private readonly CommandBus $commandBus) {}

    public function onMcpClientRegistered(McpClientRegistered $event): void
    {
        if (! $event->certify) {
            return;
        }

        $this->commandBus->dispatch(new TrustMcpClient(
            clientId: $event->clientId,
            clientName: $event->clientName,
            redirectHost: (string) parse_url($event->redirectUris[0] ?? '', PHP_URL_HOST),
            trustedByUserId: $event->registeredByUserId,
            viaReactor: true,
            initiatedByUserId: $event->registeredByUserId,
            redirectUris: $event->redirectUris,
        ));
    }
}
