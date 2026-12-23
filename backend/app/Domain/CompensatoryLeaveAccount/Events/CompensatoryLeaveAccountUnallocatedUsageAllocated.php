<?php

namespace App\Domain\CompensatoryLeaveAccount\Events;

use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

/**
 * 付与が確定した後の、未充当の消化記録の再計画(口座単位で1回の再計画につき1件)。
 *
 * `usages`は充当が1件以上できた承認済みの消化記録ごとの内訳。`allocations`は今回追加で充当した付与と量
 * (日単位の付与は`allocatedDays`、時間単位の付与は`allocatedMinutes`。もう一方は0)。
 * `unallocatedDays`・`unallocatedMinutes`は再計画後の残りの未充当量(代入で反映する)。
 *
 * @param  array<int, array{usageId: string, allocations: array<int, array{grantId: string, allocatedDays: float, allocatedMinutes: int}>, unallocatedDays: float, unallocatedMinutes: int}>  $usages
 */
class CompensatoryLeaveAccountUnallocatedUsageAllocated extends ShouldBeStored
{
    public function __construct(
        public readonly string $userId,
        public readonly array $usages,
    ) {}
}
