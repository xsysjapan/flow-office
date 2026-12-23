<?php

namespace App\Domain\Integration\Handlers;

use App\Domain\EventSourcing\Contracts\Command;
use App\Domain\EventSourcing\Contracts\CommandHandler;
use App\Domain\Integration\Aggregates\ApplicationIntegrationAggregate;
use App\Domain\Integration\Commands\EnableIntegration;
use App\Models\ApplicationIntegration;

/**
 * 無効化した連携を有効に戻す。トークンは元のまま使う(再発行しない)。
 *
 * @implements CommandHandler<EnableIntegration>
 */
class EnableIntegrationHandler implements CommandHandler
{
    public function handle(Command $command): ApplicationIntegration
    {
        assert($command instanceof EnableIntegration);

        $integration = ApplicationIntegration::query()->findOrFail($command->integrationId);

        ApplicationIntegrationAggregate::retrieve($integration->id)
            ->enable($command->enabledByUserId, now()->format('Y-m-d H:i:s'))
            ->persist();

        return $integration->refresh();
    }
}
