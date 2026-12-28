<?php

namespace App\Domain\Integration\Handlers;

use App\Domain\EventSourcing\Contracts\Command;
use App\Domain\EventSourcing\Contracts\CommandHandler;
use App\Domain\Integration\Aggregates\OAuthClientAggregate;
use App\Domain\Integration\Commands\UntrustOAuthClient;
use App\Domain\Integration\Services\OAuthClientStateWriter;
use App\Models\User;

/**
 * OAuth2クライアントの信頼を解除する。権限は要らない(ログイン済みの全ユーザー。入口で自分が関わるクライアントに限る)。未信頼なら何もしない(冪等)。
 * 解除しても既存の連携は止まらない。未記録なら先に記録してから解除する。
 *
 * @implements CommandHandler<UntrustOAuthClient>
 */
class UntrustOAuthClientHandler implements CommandHandler
{
    public function __construct(private readonly OAuthClientStateWriter $writer) {}

    public function handle(Command $command): mixed
    {
        assert($command instanceof UntrustOAuthClient);

        $actor = User::query()->findOrFail($command->changedByUserId);

        $this->writer->apply(
            $command->clientId,
            $command->context,
            fn (OAuthClientAggregate $aggregate) => $aggregate->untrust($actor->id, (string) $actor->name),
        );

        return $command->clientId;
    }
}
