<?php

namespace App\Domain\Attendance\Support;

use App\Models\AttendanceDayLeave;
use Illuminate\Database\Eloquent\Builder;

/**
 * 勤怠の休暇ビュー(attendance_day_leaves)の問い合わせ。有効な休暇(申請中 submitted・承認済み approved)
 * だけを返す。差戻し・取消の行は削除されていないため、ここで必ず除外する。
 *
 * 戻り値は値の配列(LeaveDayConflictPolicy・LeaveCalculationInput へそのまま渡せる形):
 * leave_kind, leave_request_id, user_id, work_date(Y-m-d), unit, hours, minutes,
 * special_leave_type_id, workflow_request_id, request_status, cancellation_status(取消の申請中ならsubmitted。無ければnull)
 */
final class AttendanceDayLeaves
{
    /** @return list<array<string, mixed>> */
    public function activeFor(string $userId, string $workDate): array
    {
        return $this->activeQuery($userId)
            ->where('work_date', $workDate)
            ->get()
            ->map(fn (AttendanceDayLeave $leave): array => $this->toArray($leave))
            ->values()
            ->all();
    }

    /**
     * 期間(両端を含む)の有効な休暇。Y-m-d文字列で指定する。
     *
     * @return list<array<string, mixed>>
     */
    public function activeForRange(string $userId, string $from, string $to): array
    {
        return $this->activeQuery($userId)
            ->whereBetween('work_date', [$from, $to])
            ->get()
            ->map(fn (AttendanceDayLeave $leave): array => $this->toArray($leave))
            ->values()
            ->all();
    }

    /**
     * 指定の日のどれかに有効な休暇(申請中・承認済み。種類を問わない)があるか(振替休日の同日重複の判定)。
     *
     * @param  list<string>  $dates  Y-m-d
     */
    public function hasActiveOnAnyDate(string $userId, array $dates): bool
    {
        return $this->activeQuery($userId)
            ->where(function (Builder $q) use ($dates): void {
                foreach ($dates as $date) {
                    $q->orWhereDate('work_date', $date);
                }
            })
            ->exists();
    }

    /**
     * その日が全休か(有効な休暇で判定。FullDayLeavePolicy参照)。
     */
    public function isFullDayLeave(string $userId, string $workDate): bool
    {
        return FullDayLeavePolicy::isFullDay($this->activeFor($userId, $workDate));
    }

    /**
     * 期間内(両端を含む)で全休の日の一覧(Y-m-d)。有効な休暇の日ごとに判定する。
     *
     * @return list<string>
     */
    public function fullDayLeaveDatesIn(string $userId, string $from, string $to): array
    {
        return collect($this->activeForRange($userId, $from, $to))
            ->groupBy('work_date')
            ->filter(fn ($leaves): bool => FullDayLeavePolicy::isFullDay($leaves->values()->all()))
            ->keys()
            ->values()
            ->all();
    }

    /**
     * 期間内(両端を含む)に、指定の種類の申請中(submitted)の休暇があるか。差戻し・承認済みは含まない。
     */
    public function hasSubmittedOfKindIn(string $userId, string $leaveKind, string $from, string $to): bool
    {
        return AttendanceDayLeave::query()
            ->where('user_id', $userId)
            ->where('leave_kind', $leaveKind)
            ->where('request_status', AttendanceDayLeave::STATUS_SUBMITTED)
            ->whereBetween('work_date', [$from, $to])
            ->exists();
    }

    /**
     * 期間内(両端を含む)に、種類を問わず申請中(submitted)の休暇(有給・特別休暇・代休)があるか。差戻し・承認済み・取消は含まない。
     * 月次勤怠の提出のガードが使う。
     */
    public function hasSubmittedIn(string $userId, string $from, string $to): bool
    {
        return AttendanceDayLeave::query()
            ->where('user_id', $userId)
            ->where('request_status', AttendanceDayLeave::STATUS_SUBMITTED)
            ->whereBetween('work_date', [$from, $to])
            ->exists();
    }

    /**
     * 期間内(両端を含む)に、取消の申請中(承認済みの休暇の取消の申請。種類は問わない)の休暇があるか。
     * 月次勤怠の提出のガードが使う。取消の申請が終わった(承認・差戻し・取下げ)行は含まない。
     */
    public function hasCancellationRequestedIn(string $userId, string $from, string $to): bool
    {
        return AttendanceDayLeave::query()
            ->where('user_id', $userId)
            ->where('cancellation_status', AttendanceDayLeave::CANCELLATION_SUBMITTED)
            ->whereIn('request_status', [AttendanceDayLeave::STATUS_SUBMITTED, AttendanceDayLeave::STATUS_APPROVED])
            ->whereBetween('work_date', [$from, $to])
            ->exists();
    }

    /**
     * 休暇の申請(申請ID)の指定の日の行を状態によらず返す。差戻し・取消の行も返す(利用者・取得単位を引くため)。
     * 行が無ければ null。
     *
     * @return array<string, mixed>|null
     */
    public function findByRequest(string $leaveKind, string $leaveRequestId, string $workDate): ?array
    {
        $leave = AttendanceDayLeave::query()
            ->where('leave_kind', $leaveKind)
            ->where('leave_request_id', $leaveRequestId)
            ->whereDate('work_date', $workDate)
            ->first();

        return $leave === null ? null : $this->toArray($leave);
    }

    /**
     * 休暇の申請(申請ID)の日の一覧(Y-m-d、昇順)を状態によらず返す(期間・複数日の申請は日ごとに行を持つ)。
     * 承認・差戻し・取消のイベントは日を持たないため、Reactorがここから日ごとにCommandを出す。
     *
     * @return list<string>
     */
    public function datesOfRequest(string $leaveKind, string $leaveRequestId): array
    {
        return AttendanceDayLeave::query()
            ->where('leave_kind', $leaveKind)
            ->where('leave_request_id', $leaveRequestId)
            ->orderBy('work_date')
            ->get()
            ->map(fn (AttendanceDayLeave $leave): string => substr((string) $leave->work_date, 0, 10))
            ->values()
            ->all();
    }

    private function activeQuery(string $userId): Builder
    {
        return AttendanceDayLeave::query()
            ->where('user_id', $userId)
            ->whereIn('request_status', [AttendanceDayLeave::STATUS_SUBMITTED, AttendanceDayLeave::STATUS_APPROVED])
            ->orderBy('work_date')
            ->orderBy('leave_kind')
            ->orderBy('leave_request_id');
    }

    /** @return array<string, mixed> */
    private function toArray(AttendanceDayLeave $leave): array
    {
        return [
            'leave_kind' => $leave->leave_kind,
            'leave_request_id' => $leave->leave_request_id,
            'user_id' => $leave->user_id,
            'work_date' => (string) $leave->work_date,
            'unit' => $leave->unit,
            'hours' => $leave->hours,
            'minutes' => $leave->minutes,
            'special_leave_type_id' => $leave->special_leave_type_id,
            'workflow_request_id' => $leave->workflow_request_id,
            'request_status' => $leave->request_status,
            'cancellation_status' => $leave->cancellation_status,
        ];
    }
}
