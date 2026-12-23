<?php

namespace App\Domain\Leave\Support;

use App\Models\SystemSetting;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * 休暇の付与を「残数に算入するか」の期限判定を1か所に置く(有給・特別休暇・代休で共通)。
 *
 * - 算入する: 期限が無い(expires_on が null)、または expires_on >= 今日。期限日当日は有効。
 * - 「今日」は利用者のtimezone(無ければシステム設定のdefault_timezone)での日付。サーバーのtimezoneは使わない。
 * - 残数の画面(grants/mine)・本人の残数合計(GET /leave/balance/mine)・特別休暇の充当判定
 *   (SpecialLeaveAllocationPlanner: expiresOn >= 利用日)は、同じ境界(当日は有効)で揃える。
 */
final class LeaveGrantExpiry
{
    public static function today(User $user): string
    {
        $timezone = $user->timezone ?: SystemSetting::current()->default_timezone;

        return Carbon::today($timezone)->toDateString();
    }

    /**
     * 期限内(失効していない)の付与に絞り込む条件を付ける。
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function applyTo(Builder $query, string $column, string $today): Builder
    {
        return $query->where(fn ($q) => $q->whereNull($column)->orWhereDate($column, '>=', $today));
    }
}
