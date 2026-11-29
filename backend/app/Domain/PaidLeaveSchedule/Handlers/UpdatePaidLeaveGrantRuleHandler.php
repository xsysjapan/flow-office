<?php

namespace App\Domain\PaidLeaveSchedule\Handlers;

use App\Domain\EventSourcing\Contracts\Command;
use App\Domain\EventSourcing\Contracts\CommandHandler;
use App\Domain\PaidLeaveSchedule\Aggregates\PaidLeaveGrantRuleAggregate;
use App\Domain\PaidLeaveSchedule\Commands\UpdatePaidLeaveGrantRule;
use App\Domain\PaidLeaveSchedule\Support\ActiveGrantRuleUniqueness;
use App\Domain\PaidLeaveSchedule\Support\GrantRuleSteps;
use App\Models\PaidLeaveGrantRule;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * 有給の付与ルールを編集する。送られなかった項目は現在の値を保ち、編集後の内容の全件を`paid_leave_grant_rule.updated`に記録する。
 *
 * @implements CommandHandler<UpdatePaidLeaveGrantRule>
 */
class UpdatePaidLeaveGrantRuleHandler implements CommandHandler
{
    public function handle(Command $command): mixed
    {
        assert($command instanceof UpdatePaidLeaveGrantRule);

        $aggregate = PaidLeaveGrantRuleAggregate::retrieve($command->ruleId);
        $current = $aggregate->currentState();

        if ($current === null) {
            throw (new ModelNotFoundException)->setModel(PaidLeaveGrantRule::class, [$command->ruleId]);
        }

        $steps = GrantRuleSteps::normalize($command->steps);
        GrantRuleSteps::assertNotBelowStatutoryMinimum($steps);

        $workStyleId = $command->workStyleIdGiven ? $command->workStyleId : $current['workStyleId'];
        $isActive = $command->isActive ?? $current['isActive'];

        if ($isActive) {
            ActiveGrantRuleUniqueness::assertUnique($workStyleId, $command->ruleId);
        }

        $aggregate
            ->update(
                name: $command->name,
                workStyleId: $workStyleId,
                minAttendanceRate: $command->minAttendanceRate ?? $current['minAttendanceRate'],
                firstGrantAfterMonths: $command->firstGrantAfterMonths ?? $current['firstGrantAfterMonths'],
                grantCycleMonths: $command->grantCycleMonths ?? $current['grantCycleMonths'],
                grantCycleType: $command->grantCycleType ?? $current['grantCycleType'],
                isActive: $isActive,
                steps: $steps,
            )
            ->persist();

        return null;
    }
}
