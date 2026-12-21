<?php

namespace App\Domain\Attendance\Queries;

use App\Domain\Attendance\Services\FlexSettlementSummaryCalculator;
use App\Domain\Attendance\Services\MonthlyOvertimeCalculator;
use App\Domain\Attendance\Services\ProvisionalScheduleCalculator;
use App\Domain\Attendance\Services\SpecialLeaveBalanceWarningPolicy;
use App\Domain\Attendance\Services\WeeklyOvertimeCalculator;
use App\Models\AttendanceDay;
use App\Models\AttendanceMonth;
use App\Models\EmployeeCalendarEntry;
use Illuminate\Support\Carbon;

/**
 * 月次勤怠の詳細(GET /attendance/months/{yearMonth} の組み立て)。応答の形は AttendanceController::month が決める。
 * 行の保存はしない。Eloquentモデルを返すのは既存の詳細API(リソース整形)向けで、overview は MyMonthSummaryQuery を使う。
 */
final class MyMonthDetailQuery
{
    /**
     * @return array{days: \Illuminate\Database\Eloquent\Collection<int, AttendanceDay>, schedule: \Illuminate\Support\Collection<int, EmployeeCalendarEntry>, month: ?AttendanceMonth, flex_settlement_summary: mixed, monthly_calculation_totals: array<string, mixed>, weekly_overtime_reference: mixed, special_leave_breakdown: mixed, special_leave_balance_warnings: mixed}
     */
    public function detail(string $userId, string $yearMonth): array
    {
        $days = AttendanceDay::query()
            ->with(['breaks', 'leaveSegments', 'calculation'])
            ->where('user_id', $userId)
            ->where('work_date', 'like', "{$yearMonth}%")
            ->orderBy('work_date')
            ->get();

        $calendarEntries = EmployeeCalendarEntry::query()
            ->where('user_id', $userId)
            ->where('work_date', 'like', "{$yearMonth}%")
            ->orderBy('work_date')
            ->get();
        $calendarEntries->each(fn (EmployeeCalendarEntry $entry) => $entry->schedule_source = 'employee_calendar_entry');

        $from = Carbon::parse("{$yearMonth}-01")->startOfMonth();
        $effectiveSchedule = $calendarEntries
            ->concat(app(ProvisionalScheduleCalculator::class)->fillGaps(
                $userId,
                $from->toDateString(),
                $from->copy()->endOfMonth()->toDateString(),
                $calendarEntries,
            ))
            ->sortBy(fn (EmployeeCalendarEntry $entry) => $entry->work_date)
            ->values();

        $month = AttendanceMonth::query()
            ->with(['user', 'approver'])
            ->where('user_id', $userId)
            ->where('year_month', $yearMonth)
            ->first();

        return [
            'days' => $days,
            'schedule' => $effectiveSchedule,
            'month' => $month,
            // フレックスタイム制(指示書 7.6節)のみ非nullを返す。attendance_monthsの提出前
            // (未提出でまだ行が存在しない月)でも表示できるよう、monthとは独立して都度計算する。
            'flex_settlement_summary' => app(FlexSettlementSummaryCalculator::class)->calculateForMonth($userId, $yearMonth),
            // 法定内残業/法定外残業/月60時間超残業/週40時間超残業/深夜時間等の月合計。提出前でも
            // 進捗の目安として都度計算する(提出後はattendance_months.snapshot_jsonが確定値)。
            'monthly_calculation_totals' => app(MonthlyOvertimeCalculator::class)->calculateCategoryTotals($userId, $yearMonth),
            // 月途中でも月跨ぎの週を含め、未振分を警告できるよう週別内訳も返す。
            'weekly_overtime_reference' => app(WeeklyOvertimeCalculator::class)->calculateForMonth($userId, $yearMonth),
            // 特別休暇の種類ごとの内訳(special_leave_type_id別)。上記totals内のspecial_leave_days/
            // special_leave_minutesはこの内訳の合計と一致する(MonthlyOvertimeCalculator参照)。
            'special_leave_breakdown' => app(MonthlyOvertimeCalculator::class)->calculateSpecialLeaveBreakdown($userId, $yearMonth),
            // 付与必須の特別休暇で、承認済みにもかかわらず付与残数不足などでgrant消化へ確定
            // できていないものを警告する。申請中(submitted)はWorkflow側の申請中数で別途扱う。
            // 対象の判定(付与の要否)と文言は Service が行う(原則9)。種別は勤怠側の読み取りビューから引く。
            'special_leave_balance_warnings' => app(SpecialLeaveBalanceWarningPolicy::class)->warningsFor($userId, $yearMonth),
        ];
    }
}
