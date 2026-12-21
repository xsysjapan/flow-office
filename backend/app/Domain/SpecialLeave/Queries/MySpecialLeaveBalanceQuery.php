<?php

namespace App\Domain\SpecialLeave\Queries;

use App\Domain\Leave\Support\LeaveGrantExpiry;
use App\Models\SpecialLeaveGrant;
use App\Models\SpecialLeaveGrantStatus;
use App\Models\SpecialLeaveType;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

/**
 * 本人の特別休暇の残数の読み取り。GET /special-leave/grants/mine と GET /leave/balance/mine が使う。読み取り専用。
 */
final class MySpecialLeaveBalanceQuery
{
    /**
     * 残数に算入する付与(有効・残日数>0・期限内)。期限の近い順、無期限は最後。
     *
     * @return Collection<int, SpecialLeaveGrant>
     */
    public function activeGrants(User $user): Collection
    {
        return LeaveGrantExpiry::applyTo(
            SpecialLeaveGrant::query()
                ->with('specialLeaveType')
                ->where('user_id', $user->id)
                ->where('status', SpecialLeaveGrantStatus::ACTIVE)
                ->where('remaining_days', '>', 0),
            'expires_on',
            LeaveGrantExpiry::today($user),
        )->orderByRaw('expires_on is null')->orderBy('expires_on')->get();
    }

    /**
     * 有効な(is_active)種別。付与が無くても返す(残数0で表示するため)。名前順。
     *
     * @return Collection<int, SpecialLeaveType>
     */
    public function activeTypes(): Collection
    {
        return SpecialLeaveType::query()->where('is_active', true)->orderBy('name')->get();
    }
}
