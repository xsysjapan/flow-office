<?php

namespace App\Domain\Integration\Handlers;

use App\Domain\EventSourcing\Contracts\Command;
use App\Domain\EventSourcing\Contracts\CommandHandler;
use App\Domain\Integration\Aggregates\ApplicationIntegrationAggregate;
use App\Domain\Integration\Commands\DisableIntegration;
use App\Models\ApplicationIntegration;

/**
 * 連携を無効化する。トークンは削除しない(有効化で同じトークンのまま戻せる。無効な間の拒否は連携トークンのミドルウェアで行う)。
 *
 * @implements CommandHandler<DisableIntegration>
 */
class DisableIntegrationHandler implements CommandHandler
{
    public function handle(Command $command): ApplicationIntegration
    {
        assert($command instanceof DisableIntegration);

        $integration = ApplicationIntegration::query()->findOrFail($command->integrationId);

        ApplicationIntegrationAggregate::retrieve($integration->id)
            ->disable($command->disabledByUserId, now()->format('Y-m-d H:i:s'))
            ->persist();

        return $integration->refresh();
    }
}
