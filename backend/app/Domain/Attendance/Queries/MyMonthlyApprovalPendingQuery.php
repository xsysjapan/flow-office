<?php

namespace App\Domain\Attendance\Queries;

use App\Models\AttendanceMonth;
use App\Models\AttendanceMonthStatus;
use App\Models\User;

/**
 * 自分が承認者の、提出済み(承認待ち)の月次勤怠のid。読み取り専用。
 * 月次の提出は同時にWorkflow申請(subject_type=attendance_month)も作るため、二重計上の除外は
 * 呼び出し側(MyOverviewComposer)が Workflow の承認待ちの subject_id と突き合わせて行う。
 */
final class MyMonthlyApprovalPendingQuery
{
    /**
     * @return list<string>
     */
    public function pendingMonthIds(User $user): array
    {
        return AttendanceMonth::query()
            ->where('approver_user_id', $user->id)
            ->where('status', AttendanceMonthStatus::SUBMITTED)
            ->pluck('id')
            ->map(fn ($id) => (string) $id)
            ->values()
            ->all();
    }
}
