<?php

namespace App\Domain\CompensatoryLeave\Queries;

use App\Domain\Leave\Support\LeaveGrantExpiry;
use App\Models\CompensatoryLeaveGrant;
use App\Models\CompensatoryLeaveGrantStatus;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

/**
 * 本人の残数に算入する代休付与の読み取り(取消済みを除き、残日数または残分数>0・期限内、期限の近い順)。
 * GET /compensatory-leave/grants/mine と GET /leave/balance/mine の両方が使う。読み取り専用。
 */
final class MyCompensatoryLeaveGrantsQuery
{
    /**
     * @return Collection<int, CompensatoryLeaveGrant>
     */
    public function activeGrants(User $user): Collection
    {
        return LeaveGrantExpiry::applyTo(
            CompensatoryLeaveGrant::query()
                ->where('user_id', $user->id)
                ->where('status', '!=', CompensatoryLeaveGrantStatus::CANCELLED)
                ->where(fn ($query) => $query->where('remaining_days', '>', 0)->orWhere('remaining_minutes', '>', 0)),
            'expires_on',
            LeaveGrantExpiry::today($user),
        )->orderByRaw('expires_on is null')->orderBy('expires_on')->get();
    }
}
