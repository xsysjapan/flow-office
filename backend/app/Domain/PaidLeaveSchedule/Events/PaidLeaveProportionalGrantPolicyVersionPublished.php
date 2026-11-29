<?php

namespace App\Domain\PaidLeaveSchedule\Events;

use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

/**
 * paid_leave_proportional_grant_policy.version_published
 *
 * 法定の比例付与表の新しい版を公開した。行の全件・効力の開始日(null を許す)・有効かどうかを持つ。
 * `rows`の要素は`weekly_scheduled_days_category`・`continuous_service_months`・`grant_days`。
 */
class PaidLeaveProportionalGrantPolicyVersionPublished extends ShouldBeStored
{
    /**
     * @param  list<array{weekly_scheduled_days_category: string, continuous_service_months: int, grant_days: float}>  $rows
     */
    public function __construct(
        public readonly string $version,
        public readonly ?string $effectiveFrom,
        public readonly bool $isActive,
        public readonly array $rows,
    ) {}
}
