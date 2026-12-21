<?php

namespace App\Domain\CompensatoryLeave\Queries;

use App\Domain\CompensatoryLeaveAccount\Support\CompensatoryLeaveUnallocatedTotal;
use App\Models\CompensatoryLeaveUsage;
use App\Models\User;

/**
 * 本人の代休の未充当合計(日・分を別々に)の読み取り。残数の計算(`GET /leave/balance/mine`)が使う。
 *
 * 取消以外の消化記録のうち、申請中は全量・承認済みは記録された未充当量を数える(計算規則は
 * `CompensatoryLeaveUnallocatedTotal`。口座集約の`unallocatedTotal()`と同じ規則)。代休の消化記録の読み取りのみ行う。
 */
final class MyCompensatoryLeaveUnallocatedQuery
{
    /**
     * @return array{days: float, minutes: int}
     */
    public function totalFor(User $user): array
    {
        $usages = CompensatoryLeaveUsage::query()
            ->where('user_id', $user->id)
            ->get(['usage_type', 'is_confirmed', 'used_days', 'used_minutes', 'unallocated_days', 'unallocated_minutes'])
            ->map(fn (CompensatoryLeaveUsage $usage) => [
                'confirmed' => (bool) $usage->is_confirmed,
                'hourly' => $usage->usage_type === 'hourly',
                'usedDays' => (float) $usage->used_days,
                'usedMinutes' => $usage->used_minutes !== null ? (int) $usage->used_minutes : null,
                'unallocatedDays' => (float) $usage->unallocated_days,
                'unallocatedMinutes' => (int) $usage->unallocated_minutes,
            ])
            ->all();

        return CompensatoryLeaveUnallocatedTotal::of($usages);
    }
}
