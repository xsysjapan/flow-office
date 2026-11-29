<?php

namespace App\Domain\PaidLeaveSchedule\Handlers;

use App\Domain\EventSourcing\Contracts\Command;
use App\Domain\EventSourcing\Contracts\CommandHandler;
use App\Domain\PaidLeaveSchedule\Aggregates\PaidLeaveGrantRuleAggregate;
use App\Domain\PaidLeaveSchedule\Commands\CreatePaidLeaveGrantRule;
use App\Domain\PaidLeaveSchedule\Support\ActiveGrantRuleUniqueness;
use App\Domain\PaidLeaveSchedule\Support\GrantRuleSteps;
use App\Models\PaidLeaveGrantRule;
use Ramsey\Uuid\Uuid;

/**
 * 有給の付与ルールを作成する。段の検査(重複・法定の最低日数)と、同じ勤務形態の有効なルールの重複を確かめ、
 * 既定値を決めて`paid_leave_grant_rule.created`を記録する。ルールのIDはUUID4(作成の時に発番し、イベントに持たせる)。
 *
 * @implements CommandHandler<CreatePaidLeaveGrantRule>
 */
class CreatePaidLeaveGrantRuleHandler implements CommandHandler
{
    /**
     * @return string 作成したルールのID
     */
    public function handle(Command $command): mixed
    {
        assert($command instanceof CreatePaidLeaveGrantRule);

        $steps = GrantRuleSteps::normalize($command->steps);
        GrantRuleSteps::assertNotBelowStatutoryMinimum($steps);

        $isActive = $command->isActive ?? true;
        if ($isActive) {
            ActiveGrantRuleUniqueness::assertUnique($command->workStyleId, null);
        }

        $ruleId = Uuid::uuid4()->toString();

        PaidLeaveGrantRuleAggregate::retrieve($ruleId)
            ->create(
                name: $command->name,
                workStyleId: $command->workStyleId,
                minAttendanceRate: $command->minAttendanceRate ?? 80,
                firstGrantAfterMonths: $command->firstGrantAfterMonths ?? 6,
                grantCycleMonths: $command->grantCycleMonths ?? 12,
                grantCycleType: $command->grantCycleType ?? PaidLeaveGrantRule::CYCLE_TYPE_MASS_GRANT_MONTH,
                isActive: $isActive,
                steps: $steps,
            )
            ->persist();

        return $ruleId;
    }
}
