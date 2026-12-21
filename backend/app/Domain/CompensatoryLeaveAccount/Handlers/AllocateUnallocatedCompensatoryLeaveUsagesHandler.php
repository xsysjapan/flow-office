<?php

namespace App\Domain\CompensatoryLeaveAccount\Handlers;

use App\Domain\CompensatoryLeaveAccount\Aggregates\CompensatoryLeaveAccountAggregate;
use App\Domain\CompensatoryLeaveAccount\Commands\AllocateUnallocatedCompensatoryLeaveUsages;
use App\Domain\EventSourcing\Contracts\Command;
use App\Domain\EventSourcing\Contracts\CommandHandler;

/**
 * 付与の確定後に、口座の未充当の消化記録を確定済みの付与へ再計画して充当する。充当できるものが無ければ何も記録しない(冪等)。
 *
 * @implements CommandHandler<AllocateUnallocatedCompensatoryLeaveUsages>
 */
class AllocateUnallocatedCompensatoryLeaveUsagesHandler implements CommandHandler
{
    public function handle(Command $command): mixed
    {
        assert($command instanceof AllocateUnallocatedCompensatoryLeaveUsages);

        CompensatoryLeaveAccountAggregate::retrieve(CompensatoryLeaveAccountAggregate::streamIdFor($command->userId))
            ->forUser($command->userId)
            ->allocateUnallocatedUsages()
            ->persist();

        return null;
    }
}
