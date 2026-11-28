<?php

namespace App\Domain\PaidLeaveAccount\Handlers;

use App\Domain\EventSourcing\Contracts\Command;
use App\Domain\EventSourcing\Contracts\CommandHandler;
use App\Domain\EventSourcing\Rebuild\LeaveUsageId;
use App\Domain\PaidLeaveAccount\Aggregates\PaidLeaveAccountAggregate;
use App\Domain\PaidLeaveAccount\Commands\DesignatePaidLeaveUsage;
use Illuminate\Support\Str;

/**
 * @implements CommandHandler<DesignatePaidLeaveUsage>
 */
class DesignatePaidLeaveUsageHandler implements CommandHandler
{
    public function handle(Command $command): string
    {
        assert($command instanceof DesignatePaidLeaveUsage);

        $aggregate = PaidLeaveAccountAggregate::retrieve(PaidLeaveAccountAggregate::streamIdFor($command->userId))->forUser($command->userId);

        // viaReactor=true: 同じ有給申請ID・同じ日の有効な消化記録が既にあれば何もしない(既存のusageIdを返す)。
        if ($command->viaReactor
            && $command->paidLeaveRequestId !== null
            && $aggregate->hasActiveUsageForRequestDate($command->paidLeaveRequestId, $command->usedOn)
        ) {
            return (string) $aggregate->usageIdForRequestDate($command->paidLeaveRequestId, $command->usedOn);
        }

        // 有給申請の消化記録は申請IDと日で決まるID(期間・複数日の申請は日ごとに1件)。
        $usageId = $command->paidLeaveRequestId !== null
            ? LeaveUsageId::forDate('paid_leave', $command->paidLeaveRequestId, substr($command->usedOn, 0, 10))
            : (string) Str::uuid();

        $aggregate
            ->designateUsage(
                usageId: $usageId,
                workflowRequestId: $command->workflowRequestId,
                attendanceDayId: $command->attendanceDayId,
                usedOn: $command->usedOn,
                usedDays: $command->usedDays,
                usageType: $command->usageType,
                paidLeaveRequestId: $command->paidLeaveRequestId,
                approverUserId: $command->approverUserId,
                reason: $command->reason,
                requestGroupId: $command->requestGroupId,
                hours: $command->hours,
            )
            ->persist();

        return $usageId;
    }
}
