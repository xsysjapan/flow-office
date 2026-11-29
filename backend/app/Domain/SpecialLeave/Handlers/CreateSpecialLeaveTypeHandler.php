<?php

namespace App\Domain\SpecialLeave\Handlers;

use App\Domain\EventSourcing\Contracts\Command;
use App\Domain\EventSourcing\Contracts\CommandHandler;
use App\Domain\SpecialLeave\Aggregates\SpecialLeaveTypeAggregate;
use App\Domain\SpecialLeave\Commands\CreateSpecialLeaveType;
use App\Models\SpecialLeaveType;
use Illuminate\Support\Str;

/**
 * 特別休暇の種別を作成する。種別のIDはここで発番する(UUIDv4。イベントに書いてProjectorはそれを使う)。
 * 省略された項目の既定値(有効・事前付与が必要)はここで決め、イベントに全項目を書く。
 *
 * @implements CommandHandler<CreateSpecialLeaveType>
 */
class CreateSpecialLeaveTypeHandler implements CommandHandler
{
    public const DEFAULT_IS_ACTIVE = true;

    public const DEFAULT_REQUIRES_GRANT = true;

    public function handle(Command $command): SpecialLeaveType
    {
        assert($command instanceof CreateSpecialLeaveType);

        $typeId = (string) Str::uuid();

        SpecialLeaveTypeAggregate::retrieve($typeId)->recordCreated(
            name: $command->name,
            isActive: $command->isActive ?? self::DEFAULT_IS_ACTIVE,
            requiresGrant: $command->requiresGrant ?? self::DEFAULT_REQUIRES_GRANT,
        )->persist();

        return SpecialLeaveType::query()->findOrFail($typeId);
    }
}
