<?php

namespace App\Domain\PaidLeaveAccount\Handlers;

use App\Domain\EventSourcing\Contracts\Command;
use App\Domain\EventSourcing\Contracts\CommandHandler;
use App\Domain\EventSourcing\Exceptions\DomainRuleException;
use App\Domain\PaidLeaveAccount\Aggregates\PaidLeaveAccountAggregate;
use App\Domain\PaidLeaveAccount\Commands\ConfirmPaidLeaveUsage;

/**
 * @implements CommandHandler<ConfirmPaidLeaveUsage>
 */
class ConfirmPaidLeaveUsageHandler implements CommandHandler
{
    public function handle(Command $command): mixed
    {
        assert($command instanceof ConfirmPaidLeaveUsage);

        $aggregate = PaidLeaveAccountAggregate::retrieve(PaidLeaveAccountAggregate::streamIdFor($command->userId))->forUser($command->userId);

        // usageId指定ならその1件、申請ID指定ならその申請の日ごとの消化記録すべて(期間・複数日の申請)。
        $usageIds = $command->usageId !== null
            ? [$command->usageId]
            : $aggregate->usageIdsForRequest((string) $command->paidLeaveRequestId);

        if ($usageIds === []) {
            throw new DomainRuleException("有給申請 [{$command->paidLeaveRequestId}] に対応する消化記録が存在しません。");
        }

        foreach ($usageIds as $usageId) {
            // viaReactor=true: 既に確定済みなら何もしない。
            if ($command->viaReactor && $aggregate->usageStatus($usageId) === 'confirmed') {
                continue;
            }

            $aggregate->confirmUsage(
                usageId: $usageId,
                confirmedByUserId: $command->confirmedByUserId,
            );
        }

        $aggregate->persist();

        return null;
    }
}
