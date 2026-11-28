<?php

namespace App\Domain\PaidLeaveAccount\Handlers;

use App\Domain\EventSourcing\Contracts\Command;
use App\Domain\EventSourcing\Contracts\CommandHandler;
use App\Domain\EventSourcing\Exceptions\DomainRuleException;
use App\Domain\PaidLeaveAccount\Aggregates\PaidLeaveAccountAggregate;
use App\Domain\PaidLeaveAccount\Commands\CancelPaidLeaveUsage;

/**
 * @implements CommandHandler<CancelPaidLeaveUsage>
 */
class CancelPaidLeaveUsageHandler implements CommandHandler
{
    public function handle(Command $command): mixed
    {
        assert($command instanceof CancelPaidLeaveUsage);

        $aggregate = PaidLeaveAccountAggregate::retrieve(PaidLeaveAccountAggregate::streamIdFor($command->userId))->forUser($command->userId);

        // usageId指定ならその1件、申請ID指定ならその申請の日ごとの消化記録すべて(期間・複数日の申請)。
        $usageIds = $command->usageId !== null
            ? [$command->usageId]
            : ($command->paidLeaveRequestId !== null
                ? $aggregate->usageIdsForRequest($command->paidLeaveRequestId)
                : []);

        if ($usageIds === [] && ! $command->viaReactor) {
            throw new DomainRuleException("有給申請 [{$command->paidLeaveRequestId}] に対応する消化記録が存在しません。");
        }

        foreach ($usageIds as $usageId) {
            // viaReactor=true: 消化記録が無い・既に取消済みなら何もしない。
            if ($command->viaReactor) {
                $status = $aggregate->usageStatus($usageId);

                if ($status === null || $status === 'cancelled') {
                    continue;
                }
            }

            $aggregate->cancelUsage(
                usageId: $usageId,
                cancelledByUserId: $command->cancelledByUserId,
                reason: $command->reason,
            );
        }

        $aggregate->persist();

        return null;
    }
}
