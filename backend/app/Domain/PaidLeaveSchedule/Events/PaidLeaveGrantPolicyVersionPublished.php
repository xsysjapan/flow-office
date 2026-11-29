<?php

namespace App\Domain\PaidLeaveSchedule\Events;

use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

/**
 * paid_leave_grant_policy.version_published
 *
 * 法定の通常付与表の新しい版を公開した(docs/changesets/20261128-grant-rules-events 論点2)。
 * 行の全件・効力の開始日(null を許す)・有効かどうかを持つ。`rows`の要素は`continuous_service_months`・`grant_days`。
 */
class PaidLeaveGrantPolicyVersionPublished extends ShouldBeStored
{
    /**
     * @param  list<array{continuous_service_months: int, grant_days: float}>  $rows
     */
    public function __construct(
        public readonly string $version,
        public readonly ?string $effectiveFrom,
        public readonly bool $isActive,
        public readonly array $rows,
    ) {}
}
