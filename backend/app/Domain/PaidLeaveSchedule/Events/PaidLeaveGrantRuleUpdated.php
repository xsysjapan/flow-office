<?php

namespace App\Domain\PaidLeaveSchedule\Events;

use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

/**
 * paid_leave_grant_rule.updated
 *
 * 有給の付与ルールの内容を編集した。項目と段の全件を持つ(更新で送られなかった項目は、Handlerが現在の値で補ってから入れる)。
 * 段の形は`paid_leave_grant_rule.created`と同じ。
 */
class PaidLeaveGrantRuleUpdated extends ShouldBeStored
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
