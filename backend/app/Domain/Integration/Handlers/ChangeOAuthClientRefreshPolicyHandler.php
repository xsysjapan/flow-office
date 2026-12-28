<?php

namespace App\Domain\Integration\Handlers;

use App\Domain\EventSourcing\Contracts\Command;
use App\Domain\EventSourcing\Contracts\CommandHandler;
use App\Domain\Integration\Aggregates\OAuthClientAggregate;
use App\Domain\Integration\Commands\ChangeOAuthClientRefreshPolicy;
use App\Domain\Integration\Services\OAuthClientStateWriter;
use App\Models\User;

/**
 * OAuth2クライアントのリフレッシュトークンの更新方式を変える。権限は要らない(ログイン済みの全ユーザー。入口で自分が関わるクライアントに限る)。
 * 同じ値なら何もしない(冪等)。変更は次の更新から効く。未記録なら先に記録してから変更する。
 *
 * @implements CommandHandler<ChangeOAuthClientRefreshPolicy>
 */
class ChangeOAuthClientRefreshPolicyHandler implements CommandHandler
{
    public function __construct(private readonly OAuthClientStateWriter $writer) {}

    public function handle(Command $command): mixed
    {
        assert($command instanceof ChangeOAuthClientRefreshPolicy);

        $actor = User::query()->findOrFail($command->changedByUserId);

        $this->writer->apply(
            $command->clientId,
            $command->context,
            fn (OAuthClientAggregate $aggregate) => $aggregate->changeRefreshTokenPolicy($command->refreshTokenPolicy, $actor->id, (string) $actor->name),
        );

        return $command->clientId;
    }
}
