<?php

namespace App\Domain\Integration\Handlers;

use App\Domain\AccessControl\Services\EffectiveAccessResolver;
use App\Domain\EventSourcing\Contracts\Command;
use App\Domain\EventSourcing\Contracts\CommandHandler;
use App\Domain\Integration\Aggregates\OAuthClientAggregate;
use App\Domain\Integration\Commands\BlockOAuthClient;
use App\Domain\Integration\Services\ApplicationClientTrustPolicy;
use App\Domain\Integration\Services\OAuthClientStateWriter;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * 管理者がOAuth2クライアントをブロックする。権限(`oauth_client.trust`)は本人の全社の権限で判定する。
 * 同じ状態なら何もしない(冪等)。信頼とは独立(信頼の状態は変えない)。トークン・連携は失効させない(連携の呼び出しは403`client_blocked`で止まる)。
 * 未記録なら先に記録してからブロックする。
 *
 * @implements CommandHandler<BlockOAuthClient>
 */
class BlockOAuthClientHandler implements CommandHandler
{
    public function __construct(
        private readonly EffectiveAccessResolver $access,
        private readonly OAuthClientStateWriter $writer,
    ) {}

    public function handle(Command $command): mixed
    {
        assert($command instanceof BlockOAuthClient);

        $actor = User::query()->findOrFail($command->changedByUserId);
        if (! $this->access->hasGlobalPermission($actor, ApplicationClientTrustPolicy::PERMISSION)) {
            throw new AuthorizationException('OAuth2クライアントをブロックするには、管理権限が必要です。');
        }

        $this->writer->apply(
            $command->clientId,
            $command->context,
            fn (OAuthClientAggregate $aggregate) => $aggregate->block($actor->id, (string) $actor->name, $command->note),
        );

        return $command->clientId;
    }
}
