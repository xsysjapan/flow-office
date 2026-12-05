<?php

namespace App\Domain\Attendance\Services;

use App\Models\AttendanceSpecialLeaveShortage;
use App\Models\AttendanceSpecialLeaveType;
use Illuminate\Support\Collection;

/**
 * 特別休暇の残数警告(承認済みにもかかわらず付与残数不足で消化へ反映できていない休暇)の判定と文言の組み立て。
 *
 * 警告の対象は付与の要否(requires_grant)が true の種別だけ。種別の名前・付与の要否は勤怠側の読み取りビュー
 * (attendance_special_leave_types)から引く(特別休暇の種別の表は読まない。原則15)。無効にした種別も名前は引く(is_active では絞らない)。
 * 種別が見つからない行は付与の要否を判定できないため警告しない(作り直しの前の短い間のみ起きる)。
 * 種別名が無いときはIDを出さず、文言では「特別休暇」と書く。
 */
final class SpecialLeaveBalanceWarningPolicy
{
    /**
     * 対象月の警告を返す(勤怠の残数不足のビューを読む。Controllerは呼ぶだけ)。
     *
     * @return list<array{special_leave_request_id: string, special_leave_type_id: string|null, special_leave_type_name: string|null, used_on: string|null, requested_days: float, used_minutes: int|null, message: string}>
     */
    public function warningsFor(string $userId, string $yearMonth): array
    {
        // 承認(確定)で充当できなかった日数が残っている行が対象。
        $shortages = AttendanceSpecialLeaveShortage::query()
            ->where('user_id', $userId)
            ->whereBetween('work_date', ["{$yearMonth}-01", "{$yearMonth}-31"])
            ->where('unallocated_days', '>', 0)
            ->orderBy('work_date')
            ->get();

        return $this->warnings($shortages);
    }

    /**
     * 残数不足の行から警告を組み立てる(付与の要否が true の種別の行だけ)。
     *
     * @param  Collection<int, AttendanceSpecialLeaveShortage>  $shortages
     * @return list<array{special_leave_request_id: string, special_leave_type_id: string|null, special_leave_type_name: string|null, used_on: string|null, requested_days: float, used_minutes: int|null, message: string}>
     */
    public function warnings(Collection $shortages): array
    {
        $types = AttendanceSpecialLeaveType::query()
            ->whereIn('id', $shortages->pluck('special_leave_type_id')->unique()->values()->all())
            ->get()
            ->keyBy('id');

        return $shortages
            ->filter(fn (AttendanceSpecialLeaveShortage $shortage): bool => (bool) $types->get($shortage->special_leave_type_id)?->requires_grant)
            ->map(fn (AttendanceSpecialLeaveShortage $shortage) => [
                'special_leave_request_id' => $shortage->special_leave_request_id,
                'special_leave_type_id' => $shortage->special_leave_type_id,
                'special_leave_type_name' => $types->get($shortage->special_leave_type_id)?->name,
                'used_on' => $shortage->work_date,
                'requested_days' => (float) $shortage->used_days,
                'used_minutes' => $shortage->used_minutes,
                'message' => sprintf(
                    '%s の%sは付与残数不足のため、承認済みですが特別休暇残数へ消化反映されていません。',
                    $shortage->work_date,
                    $types->get($shortage->special_leave_type_id)?->name ?? '特別休暇',
                ),
            ])
            ->values()
            ->all();
    }
}
