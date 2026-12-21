<?php

namespace App\Domain\CompensatoryLeaveAccount\Reactors;

use App\Domain\CompensatoryLeaveAccount\Commands\AllocateUnallocatedCompensatoryLeaveUsages;
use App\Domain\CompensatoryLeaveAccount\Events\CompensatoryLeaveAccountGrantConfirmed;
use App\Domain\EventSourcing\CommandBus;
use Spatie\EventSourcing\EventHandlers\Reactors\Reactor;

/**
 * 代休の付与が確定した(月次提出で下書きが確定した)ことを受けて、その口座の未充当の消化記録を確定済みの付与へ再計画する
 * (仕様 決定2・3。有給の`UnallocatedUsageOnPaidLeaveGrantReactor`と同じ形)。
 *
 * 発行するCommandは`viaReactor=true`。1回の提出で複数の付与が確定しても、再計画は口座単位で、2回目以降は未充当が
 * 無いため何も記録しない(冪等)。
 */
class AllocateUnallocatedUsagesOnCompensatoryGrantConfirmedReactor extends Reactor
{
    public function __construct(private readonly CommandBus $commandBus) {}

    public function onCompensatoryLeaveAccountGrantConfirmed(CompensatoryLeaveAccountGrantConfirmed $event): void
    {
        $this->commandBus->dispatch(new AllocateUnallocatedCompensatoryLeaveUsages(
            userId: $event->userId,
            viaReactor: true,
            initiatedByUserId: null,
        ));
    }
}
