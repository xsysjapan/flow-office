<?php

namespace App\Domain\PaidLeaveSchedule\Events;

use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

/**
 * paid_leave_grant_rule.created
 *
 * 有給の付与ルールが作成された(1ルール=1集約。docs/changesets/20261128-grant-rules-events 論点2)。
 * 項目と段(steps)の全件を持つ(差分にしない)。`steps`の要素は`grant_category`・`continuous_service_months`・`grant_days`。
 * 既定値(80・6・12 等)はHandlerが決めて、このイベントに入れる。
 */
class PaidLeaveGrantRuleCreated extends ShouldBeStored
{
    /**
     * @param  list<array{grant_category: string, continuous_service_months: int, grant_days: int}>  $steps
     */
    public function __construct(
        public readonly string $ruleId,
        public readonly string $name,
        public readonly ?string $workStyleId,
        public readonly int $minAttendanceRate,
        public readonly int $firstGrantAfterMonths,
        public readonly int $grantCycleMonths,
        public readonly string $grantCycleType,
        public readonly bool $isActive,
        public readonly array $steps,
    ) {}
}
