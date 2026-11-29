<?php

namespace App\Domain\Leave\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * 承認者が承認時に「直近1年間で対象社員がこの休暇をどれだけ取得しているか」を
 * 参考にできるようにするための集計(自動付与に依らない目視判断の補助。今のところ
 * 特定の日数上限をシステム側で強制するルールではない)。対象は申請中(submitted)・
 * 承認済み(approved)の行のみとし、差戻し・取消済みは含めない。
 * 集計は休暇の文脈の日の子テーブルから行う(期間・複数日の申請に対応)。
 *
 * 引数 $requestModelClass は PaidLeaveRequest::class・SpecialLeaveRequest::class・CompensatoryLeaveRequest::class(`days`の関連を持つモデル)。
 */
final class LeaveUsageQuery
{
    public static function usedDaysWithinPastYear(
        string $userId,
        string $requestModelClass,
        ?string $specialLeaveTypeId = null,
    ): float {
        return self::sumDays($userId, $requestModelClass, ['submitted', 'approved'], $specialLeaveTypeId);
    }

    /**
     * 直近1年間の日数を「申請中(submitted、未承認)」と「承認済み(approved)」に分けて集計する。
     * 残数(`*_grants.remaining_days`)は承認済み分の消化のみを反映するため、承認前でも
     * どれだけ申請が積み上がっているかを別枠で可視化するために使う
     * (勤怠編集時点で残数不足でも申請自体は成立させる方針のため、申請中の数字だけでは
     * 残数が正しく減っていないことを承認者・本人双方が把握できるようにする)。
     *
     * @return array{pending_days: float, approved_days: float}
     */
    public static function usageBreakdownWithinPastYear(
        string $userId,
        string $requestModelClass,
        ?string $specialLeaveTypeId = null,
    ): array {
        return [
            'pending_days' => self::sumDays($userId, $requestModelClass, ['submitted'], $specialLeaveTypeId),
            'approved_days' => self::sumDays($userId, $requestModelClass, ['approved'], $specialLeaveTypeId),
        ];
    }

    /**
     * 休暇の文脈の日の子テーブル(`days`)から、直近1年間の日の分だけを合計する。期間・複数日の申請は
     * 申請の日数(requested_days)を日の数で按分し、1年より前の日は含めない(1日の申請は今までどおり
     * requested_daysそのもの)。
     *
     * @param  class-string<Model>  $requestModelClass
     * @param  list<string>  $statuses
     */
    private static function sumDays(string $userId, string $requestModelClass, array $statuses, ?string $specialLeaveTypeId): float
    {
        $since = Carbon::now()->subYear()->startOfDay()->toDateString();

        $requests = $requestModelClass::query()
            ->where('user_id', $userId)
            ->whereIn('status', $statuses)
            ->whereHas('days', fn ($query) => $query->whereDate('work_date', '>=', $since))
            ->when($specialLeaveTypeId !== null, fn ($query) => $query->where('special_leave_type_id', $specialLeaveTypeId))
            ->with('days')
            ->get();

        $total = 0.0;
        foreach ($requests as $request) {
            $dayCount = $request->days->count();
            $inRange = $request->days->filter(fn ($day): bool => substr((string) $day->work_date, 0, 10) >= $since)->count();

            $total += (float) $request->requested_days * $inRange / $dayCount;
        }

        return $total;
    }
}
