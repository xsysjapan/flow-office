<?php

namespace App\Domain\Integration\Reactors;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\Integration\Commands\RecordOAuthClient;
use App\Domain\Integration\Events\ApplicationIntegrationRegistered;
use App\Domain\Integration\Support\OAuthClientContext;
use Spatie\EventSourcing\EventHandlers\Reactors\Reactor;

/**
 * MCP連携が許可された(`application_integration.registered`)とき、そのOAuth2クライアントがまだ記録されていなければ、自動信頼ルールの
 * 評価結果で記録する(`RecordOAuthClient`。記録済みなら何もしない=冪等。docs/changesets/20261227-oauth-client-trust 論点3・仕様確定事項8)。
 * 同期・1トランザクション(原則15・17。1回の許可=1Command+連鎖)。DCRの直後の最初の許可が、backendにとっての初回の登録になる。
 *
 * client_idの無い連携(個人トークン・旧い連携)は何もしない。評価の入力は、イベントのリダイレクトURL(`redirectUris`。無ければ空)と
 * 事前登録の別(`preRegistered`=mcpの署名クレームverified)。
 */
class RecordOAuthClientOnIntegrationRegistered extends Reactor
{
    public function __construct(private readonly CommandBus $commandBus) {}

    public function onApplicationIntegrationRegistered(ApplicationIntegrationRegistered $event): void
    {
        if ($event->clientId === null || $event->clientId === '') {
            return;
        }

        $this->commandBus->dispatch(new RecordOAuthClient(
            clientId: $event->clientId,
            context: new OAuthClientContext(
                clientName: $event->clientName,
                redirectUris: $event->redirectUris ?? [],
                preRegistered: $event->preRegistered === true,
            ),
        ));
    }
}
