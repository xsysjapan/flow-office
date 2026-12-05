<?php

namespace App\Domain\SpecialLeave\Aggregates;

use App\Domain\SpecialLeave\Events\SpecialLeaveGrantRuleCreated;
use Spatie\EventSourcing\AggregateRoots\AggregateRoot;

/**
 * 特別休暇の付与ルール1件の集約(集約IDはルールのUUID)。
 * 更新・削除のAPIは無いため、現時点では作成のイベントを記録するだけ(状態は持たない)。
 */
class SpecialLeaveGrantRuleAggregate extends AggregateRoot
{
    /**
     * @param  list<array{continuous_service_months: int, grant_days: int}>  $steps
     */
    public function recordCreated(
        string $specialLeaveTypeId,
        string $name,
        ?string $workStyleId,
        int $minAttendanceRate,
        int $firstGrantAfterMonths,
        int $grantCycleMonths,
        ?int $expiresAfterMonths,
        bool $isActive,
        array $steps,
        ?string $actorUserId,
    ): self {
        $this->recordThat(new SpecialLeaveGrantRuleCreated(
            specialLeaveTypeId: $specialLeaveTypeId,
            name: $name,
            workStyleId: $workStyleId,
            minAttendanceRate: $minAttendanceRate,
            firstGrantAfterMonths: $firstGrantAfterMonths,
            grantCycleMonths: $grantCycleMonths,
            expiresAfterMonths: $expiresAfterMonths,
            isActive: $isActive,
            steps: $steps,
            actorUserId: $actorUserId,
        ));

        return $this;
    }
}
