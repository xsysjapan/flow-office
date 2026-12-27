<?php

namespace App\Domain\Integration\Handlers;

use App\Domain\AccessControl\Services\EffectiveAccessResolver;
use App\Domain\EventSourcing\Contracts\Command;
use App\Domain\EventSourcing\Contracts\CommandHandler;
use App\Domain\Integration\Aggregates\McpDestinationTrustAggregate;
use App\Domain\Integration\Commands\ChangeMcpDestinationRefreshPolicy;
use App\Domain\Integration\Services\McpClientTrustPolicy;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * 認定済みの接続先のリフレッシュトークンの扱いを変える(`rotate`・`reuse`)。同じ値なら何もしない。
 * 未認定は DomainRuleException(422)。変更は次の更新から効く(`/access/me`は毎回ReadModelから導出する)。
 *
 * @implements CommandHandler<ChangeMcpDestinationRefreshPolicy>
 */
class ChangeMcpDestinationRefreshPolicyHandler implements CommandHandler
{
    public function __construct(private readonly EffectiveAccessResolver $access) {}

    public function handle(Command $command): mixed
    {
        assert($command instanceof ChangeMcpDestinationRefreshPolicy);

        $actor = User::query()->findOrFail($command->changedByUserId);
        if (! $this->access->hasGlobalPermission($actor, McpClientTrustPolicy::PERMISSION)) {
            throw new AuthorizationException('接続先の設定を変えるには、管理権限が必要です。');
        }

        McpDestinationTrustAggregate::retrieve($command->destinationId)
            ->changeRefreshTokenPolicy($command->refreshTokenPolicy, $actor->id, (string) $actor->name)
            ->persist();

        return $command->destinationId;
    }
}
