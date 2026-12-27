<?php

namespace App\Domain\Integration\Handlers;

use App\Domain\AccessControl\Services\EffectiveAccessResolver;
use App\Domain\EventSourcing\Contracts\Command;
use App\Domain\EventSourcing\Contracts\CommandHandler;
use App\Domain\Integration\Aggregates\McpDestinationTrustAggregate;
use App\Domain\Integration\Commands\UntrustMcpDestination;
use App\Domain\Integration\Services\McpClientTrustPolicy;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * 接続先の認定を解除する。未認定なら何もしない(冪等)。解除しても既存の連携は止まらない
 * (次の更新から、この接続先による扱い=入れ替えなし、が無くなる)。
 *
 * @implements CommandHandler<UntrustMcpDestination>
 */
class UntrustMcpDestinationHandler implements CommandHandler
{
    public function __construct(private readonly EffectiveAccessResolver $access) {}

    public function handle(Command $command): mixed
    {
        assert($command instanceof UntrustMcpDestination);

        $actor = User::query()->findOrFail($command->untrustedByUserId);
        if (! $this->access->hasGlobalPermission($actor, McpClientTrustPolicy::PERMISSION)) {
            throw new AuthorizationException('接続先の認定を解除するには、管理権限が必要です。');
        }

        McpDestinationTrustAggregate::retrieve($command->destinationId)
            ->untrust($actor->id, (string) $actor->name)
            ->persist();

        return $command->destinationId;
    }
}
