<?php

namespace App\Domain\Attendance\Queries;

use App\Domain\Attendance\Queries\Dto\MonthSummary;
use App\Domain\Attendance\Services\MonthlyOvertimeCalculator;
use App\Models\AttendanceMonth;
use App\Models\AttendanceMonthStatus;

/**
 * 本人の月次の要約(残業時間・勤務日数・確定状況)。overview の month ブロックが使う。読み取り専用。
 *
 * 値の出どころ: 提出以降(submitted・approved・closed)の月は attendance_months.snapshot_json(提出時の確定値)、
 * それ以外(未提出・差戻し・行なし)は MonthlyOvertimeCalculator で都度集計する。
 * 残業時間 = 所定外法定内 + 所定外法定外(docs/07-usecases-attendance.md 「簡易表示」)。
 * 古いsnapshotにキーが無い場合は 0 として扱う。
 */
final class MyMonthSummaryQuery
{
    /** snapshot_json を確定値として使う状態(提出以降)。 */
    private const SNAPSHOT_STATUSES = [
        AttendanceMonthStatus::SUBMITTED,
        AttendanceMonthStatus::APPROVED,
        AttendanceMonthStatus::CLOSED,
    ];

    public function __construct(private MonthlyOvertimeCalculator $calculator) {}

    public function summary(string $userId, string $yearMonth): MonthSummary
    {
        $month = AttendanceMonth::query()
            ->where('user_id', $userId)
            ->where('year_month', $yearMonth)
            ->first();

        $status = $month?->status ?? AttendanceMonthStatus::NOT_SUBMITTED;

        $totals = ($month && in_array($status, self::SNAPSHOT_STATUSES, true) && is_array($month->snapshot_json))
            ? $month->snapshot_json
            : $this->calculator->calculateCategoryTotals($userId, $yearMonth);

        return new MonthSummary(
            yearMonth: $yearMonth,
            status: (string) $status,
            overtimeMinutes: (int) ($totals['non_prescribed_statutory_within_work_minutes'] ?? 0)
                + (int) ($totals['non_prescribed_statutory_excess_work_minutes'] ?? 0),
            workedDays: (int) ($totals['worked_days'] ?? 0),
        );
    }
}
