<?php

namespace App\Domain\Integration\Reactors;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\Integration\Commands\TrustMcpDestination;
use App\Domain\Integration\Events\McpClientTrusted;
use App\Domain\Integration\Support\McpDestinationUri;
use App\Domain\Integration\Support\McpRefreshTokenPolicy;
use Illuminate\Support\Str;
use Spatie\EventSourcing\EventHandlers\Reactors\Reactor;

/**
 * クライアントが認定された(`mcp_client.trusted`)とき、そのクライアントのリダイレクトURIの各々を接続先として認定する
 * (docs/changesets/20261227-trusted-destination 決定7。原則15・17。同期・1トランザクション)。
 *
 * 更新の扱いは`rotate`(既定)。ラベルはクライアント名。認定の操作主体はクライアントを認定した者。
 * 旧イベント(`redirectUris`がnull)は接続先を作らない。規格上の使えないURI(検証に失敗するもの)は飛ばす
 * (1件の不正で認定の連鎖全体を失敗させない)。認定済みの接続先は何もしない(冪等)。
 */
class TrustMcpDestinationsOnMcpClientTrustedReactor extends Reactor
{
    public function __construct(private readonly CommandBus $commandBus) {}

    public function onMcpClientTrusted(McpClientTrusted $event): void
    {
        if ($event->redirectUris === null) {
            return;
        }

        foreach ($event->redirectUris as $redirectUri) {
            if (McpDestinationUri::normalize($redirectUri) === null) {
                continue;
            }

            $this->commandBus->dispatch(new TrustMcpDestination(
                redirectUri: $redirectUri,
                label: Str::limit($event->clientName, 255, ''),
                refreshTokenPolicy: McpRefreshTokenPolicy::ROTATE,
                trustedByUserId: $event->trustedByUserId,
                viaReactor: true,
            ));
        }
    }
}
