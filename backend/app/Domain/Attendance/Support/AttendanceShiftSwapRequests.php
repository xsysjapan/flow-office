<?php

namespace App\Domain\Attendance\Support;

use App\Models\AttendanceShiftSwapRequest;
use Illuminate\Database\Eloquent\Builder;

/**
 * 勤怠の振替休日ビュー(attendance_shift_swap_requests)の問い合わせ。月次勤怠の提出ガードと、
 * 承認時の勤務予定の入れ替え(Reactor)が使う。ShiftSwap文脈の表は読まない。
 */
final class AttendanceShiftSwapRequests
{
    /**
     * 期間(両端を含む。Y-m-d)に、対象日(target_date)または振替先日(substitute_date)が入る申請中(pending)の
     * 振替休日があるか。月をまたぐ振替は両方の月で真になる。
     */
    public function hasPendingIn(string $userId, string $from, string $to): bool
    {
        return $this->pendingQuery($userId)
            ->where(function (Builder $query) use ($from, $to): void {
                $query->where(function (Builder $q) use ($from, $to): void {
                    $q->whereDate('target_date', '>=', $from)->whereDate('target_date', '<=', $to);
                })->orWhere(function (Builder $q) use ($from, $to): void {
                    $q->whereDate('substitute_date', '>=', $from)->whereDate('substitute_date', '<=', $to);
                });
            })
            ->exists();
    }

    /**
     * 指定の日のどれかを対象日・振替先日に持つ申請中(pending)の振替休日があるか(二重申請の判定)。
     * $exceptRequestId の申請は除く。
     *
     * @param  list<string>  $dates  Y-m-d
     */
    public function hasPendingOnAnyDate(string $userId, array $dates, ?string $exceptRequestId = null): bool
    {
        $query = $this->pendingQuery($userId)
            ->where(function (Builder $q) use ($dates): void {
                foreach ($dates as $date) {
                    $q->orWhereDate('target_date', $date)->orWhereDate('substitute_date', $date);
                }
            });

        if ($exceptRequestId !== null) {
            $query->where('request_id', '!=', $exceptRequestId);
        }

        return $query->exists();
    }

    /**
     * 申請(申請ID)の社員・対象日・振替先日を、状態によらず返す。行が無ければ null。
     * 承認のイベントは日を持たないため、Reactorがここから引く。
     *
     * @return array{employee_id: string, target_date: string, substitute_date: string, status: string}|null
     */
    public function findByRequest(string $requestId): ?array
    {
        $row = AttendanceShiftSwapRequest::query()->where('request_id', $requestId)->first();

        if ($row === null) {
            return null;
        }

        return [
            'employee_id' => (string) $row->employee_id,
            'target_date' => substr((string) $row->target_date, 0, 10),
            'substitute_date' => substr((string) $row->substitute_date, 0, 10),
            'status' => (string) $row->status,
        ];
    }

    private function pendingQuery(string $userId): Builder
    {
        return AttendanceShiftSwapRequest::query()
            ->where('employee_id', $userId)
            ->where('status', AttendanceShiftSwapRequest::STATUS_PENDING);
    }
}
