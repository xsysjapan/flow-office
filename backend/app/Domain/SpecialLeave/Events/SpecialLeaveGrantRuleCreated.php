<?php

namespace App\Domain\SpecialLeave\Events;

use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

/**
 * special_leave_grant_rule.created
 *
 * 特別休暇の付与ルールが作成されたことを表す。ルールの全項目と段(勤続月数・付与日数)の全件を持つ(差分にしない)。
 * 集約ID(aggregate_root_uuid)がルールのID。作り直し(再生)で同じ行を作るため、既定値を決めた後の値を書く。
 *
 * @param  list<array{continuous_service_months: int, grant_days: int}>  $steps
 */
class SpecialLeaveGrantRuleCreated extends ShouldBeStored
{
    public readonly string $specialLeaveTypeId;

    public function __construct(
        string|int $specialLeaveTypeId,
        public readonly string $name,
        public readonly ?string $workStyleId,
        public readonly int $minAttendanceRate,
        public readonly int $firstGrantAfterMonths,
        public readonly int $grantCycleMonths,
        public readonly ?int $expiresAfterMonths,
        public readonly bool $isActive,
        public readonly array $steps,
        public readonly ?string $actorUserId,
    ) {
        $this->specialLeaveTypeId = (string) $specialLeaveTypeId;
    }
}
