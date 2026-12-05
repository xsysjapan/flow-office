<?php

namespace App\Domain\SpecialLeaveAccount\Handlers;

use App\Domain\EventSourcing\Contracts\Command;
use App\Domain\EventSourcing\Contracts\CommandHandler;
use App\Domain\EventSourcing\Rebuild\LeaveUsageId;
use App\Domain\SpecialLeaveAccount\Aggregates\SpecialLeaveAccountAggregate;
use App\Domain\SpecialLeaveAccount\Commands\DesignateSpecialLeaveUsage;

/**
 * 申請に対応する消化記録を作成する(充当は行わない)。消化記録IDは発行して返す。
 *
 * @implements CommandHandler<DesignateSpecialLeaveUsage>
 */
class DesignateSpecialLeaveUsageHandler implements CommandHandler
{
    public function handle(Command $command): string
    {
        assert($command instanceof DesignateSpecialLeaveUsage);

        $aggregate = SpecialLeaveAccountAggregate::retrieve(SpecialLeaveAccountAggregate::streamIdFor($command->userId));

        // viaReactor=true: 同じ申請・同じ日の有効な消化記録が既にあれば何もしない(既存のusageIdを返す)。
        if ($command->viaReactor && $aggregate->hasActiveUsageForRequestDate($command->requestId, $command->usedOn)) {
            return (string) $aggregate->usageIdForRequestDate($command->requestId, $command->usedOn);
        }

        // 消化記録は申請IDと日で決まるID(期間・複数日の申請は日ごとに1件)。
        $usageId = LeaveUsageId::forDate('special_leave', $command->requestId, substr($command->usedOn, 0, 10));

        $aggregate
            ->designateUsage(
                usageId: $usageId,
                requestId: $command->requestId,
                specialLeaveTypeId: $command->specialLeaveTypeId,
                usedOn: $command->usedOn,
                usageType: $command->usageType,
                usedDays: $command->usedDays,
                usedMinutes: $command->usedMinutes,
                userId: $command->userId,
            )
            ->persist();

        return $usageId;
    }
}
