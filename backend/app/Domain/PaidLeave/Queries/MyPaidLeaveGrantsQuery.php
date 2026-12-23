<?php

namespace App\Domain\PaidLeave\Queries;

use App\Domain\Leave\Support\LeaveGrantExpiry;
use App\Models\PaidLeaveGrant;
use App\Models\PaidLeaveGrantStatus;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

/**
 * 本人の残数に算入する有給付与の読み取り(有効・残日数>0・期限内、期限の昇順)。
 * GET /paid-leave/grants/mine と GET /leave/balance/mine の両方が使う。読み取り専用。
 */
final class MyPaidLeaveGrantsQuery
{
    /**
     * @return Collection<int, PaidLeaveGrant>
     */
    public function activeGrants(User $user): Collection
    {
        return LeaveGrantExpiry::applyTo(
            PaidLeaveGrant::query()
                ->where('user_id', $user->id)
                ->where('status', PaidLeaveGrantStatus::ACTIVE)
                ->where('remaining_days', '>', 0),
            'expires_on',
            LeaveGrantExpiry::today($user),
        )->orderBy('expires_on')->get();
    }
}
