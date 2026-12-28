<?php

namespace App\Domain\Integration\Handlers;

use App\Domain\AccessControl\Services\EffectiveAccessResolver;
use App\Domain\EventSourcing\Contracts\Command;
use App\Domain\EventSourcing\Contracts\CommandHandler;
use App\Domain\Integration\Aggregates\OAuthClientAggregate;
use App\Domain\Integration\Commands\UnblockOAuthClient;
use App\Domain\Integration\Services\ApplicationClientTrustPolicy;
use App\Domain\Integration\Services\OAuthClientStateWriter;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * 管理者がOAuth2クライアントのブロックを解除する。権限(`oauth_client.trust`)は本人の全社の権限で判定する。
 * ブロック中でなければ何もしない(冪等)。連携の無効化は解除しない(無効化はブロックとは別の状態)。
 *
 * @implements CommandHandler<UnblockOAuthClient>
 */
class UnblockOAuthClientHandler implements CommandHandler
{
    public function __construct(
        private readonly EffectiveAccessResolver $access,
        private readonly OAuthClientStateWriter $writer,
    ) {}

    public function handle(Command $command): mixed
    {
        assert($command instanceof UnblockOAuthClient);

        $actor = User::query()->findOrFail($command->changedByUserId);
        if (! $this->access->hasGlobalPermission($actor, ApplicationClientTrustPolicy::PERMISSION)) {
            throw new AuthorizationException('OAuth2クライアントのブロックを解除するには、管理権限が必要です。');
        }

        $this->writer->apply(
            $command->clientId,
            $command->context,
            fn (OAuthClientAggregate $aggregate) => $aggregate->unblock($actor->id, (string) $actor->name, $command->note),
        );

        return $command->clientId;
    }
}
