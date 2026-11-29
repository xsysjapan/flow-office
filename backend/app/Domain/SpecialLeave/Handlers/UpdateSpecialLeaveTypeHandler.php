<?php

namespace App\Domain\SpecialLeave\Handlers;

use App\Domain\EventSourcing\Contracts\Command;
use App\Domain\EventSourcing\Contracts\CommandHandler;
use App\Domain\SpecialLeave\Aggregates\SpecialLeaveTypeAggregate;
use App\Domain\SpecialLeave\Commands\UpdateSpecialLeaveType;
use App\Models\SpecialLeaveType;

/**
 * 特別休暇の種別を更新する。省略された項目(null)は集約の現在値を使い、イベントには全項目を書く。
 *
 * @implements CommandHandler<UpdateSpecialLeaveType>
 */
class UpdateSpecialLeaveTypeHandler implements CommandHandler
{
    public function handle(Command $command): SpecialLeaveType
    {
        assert($command instanceof UpdateSpecialLeaveType);

        SpecialLeaveTypeAggregate::retrieve($command->specialLeaveTypeId)->recordUpdated(
            name: $command->name,
            isActive: $command->isActive,
            requiresGrant: $command->requiresGrant,
        )->persist();

        return SpecialLeaveType::query()->findOrFail($command->specialLeaveTypeId);
    }
}
