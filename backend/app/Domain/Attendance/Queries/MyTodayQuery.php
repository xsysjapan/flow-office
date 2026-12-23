<?php

namespace App\Domain\Attendance\Queries;

use App\Domain\Attendance\Queries\Dto\TodaySummary;
use App\Domain\Attendance\Support\AttendanceDayLeaves;
use App\Models\AttendanceDay;
use App\Models\AttendanceDayStatus;
use App\Models\EmployeeCalendarEntry;
use App\Models\SystemSetting;
use App\Models\User;
use App\Support\LocalDateTime;
use Illuminate\Support\Carbon;

/**
 * 本人の「今日」の勤怠の読み取り。GET /attendance/today(AttendanceController::today)と
 * GET /me/overview の today ブロックが使う。読み取り専用(行を保存しない。勤務実績が無い日は未着手の一時的な行を返す)。
 */
final class MyTodayQuery
{
    /**
     * 今日の勤怠(モデル)。`/attendance/today` の応答(AttendanceDayResource)にそのまま載せる。
     * 他の入口(overview)は summary() を使う。$today は利用者のタイムゾーン基準の日付(Y-m-d)。
     */
    public function day(User $user, string $today): AttendanceDay
    {
        $day = AttendanceDay::query()
            ->with(['breaks', 'leaveSegments', 'calculation'])
            ->where('user_id', $user->id)
            ->whereDate('work_date', $today)
            ->first();

        $shift = EmployeeCalendarEntry::query()
            ->where('user_id', $user->id)
            ->whereDate('work_date', $today)
            ->first();

        if ($day === null) {
            $day = new AttendanceDay([
                'user_id' => $user->id,
                'work_date' => $today,
                'status' => AttendanceDayStatus::NOT_STARTED,
            ]);
            $day->setRelation('breaks', collect());
            $day->setRelation('leaveSegments', collect());
        }

        // 勤務予定(shift)は勤務実績とは異なり出張先の現地時刻を持たないため、一般の日時と
        // 同様にシステムのデフォルトタイムゾーンのオフセットを付与する (docs/03-architecture.md 3.4)。
        $defaultTimezone = SystemSetting::current()->default_timezone;
        $day->setAttribute('planned_start_at', LocalDateTime::toIso8601($shift?->planned_start_at, $defaultTimezone));
        $day->setAttribute('planned_end_at', LocalDateTime::toIso8601($shift?->planned_end_at, $defaultTimezone));

        return $day;
    }

    /**
     * 今日の勤怠の要約(overview用のDTO)。day() と同じ行・同じ予定時刻の規則から作る。
     */
    public function summary(User $user, string $today): TodaySummary
    {
        $day = $this->day($user, $today);
        $offset = $day->utc_offset_minutes;

        $breaks = $day->breaks->map(fn ($break) => [
            'id' => $break->id,
            'break_start_at' => LocalDateTime::formatWithOffsetMinutes($break->break_start_at, $offset),
            'break_end_at' => LocalDateTime::formatWithOffsetMinutes($break->break_end_at, $offset),
        ])->values()->all();

        $leaveSegments = $day->leaveSegments->map(fn ($segment) => [
            'id' => $segment->id,
            'start_at' => LocalDateTime::formatWithOffsetMinutes($segment->start_at, $offset),
            'end_at' => LocalDateTime::formatWithOffsetMinutes($segment->end_at, $offset),
            'note' => $segment->note,
        ])->values()->all();

        // その日の休暇(休暇ビューの申請中・承認済み)。AttendanceDayResource::leavesOn と同じ元データ。
        $leaves = collect(app(AttendanceDayLeaves::class)->activeFor($user->id, $today))
            ->map(fn (array $leave): array => [
                'leave_kind' => $leave['leave_kind'],
                'unit' => $leave['unit'],
                'hours' => $leave['hours'] === null ? null : (float) $leave['hours'],
                'minutes' => $leave['minutes'],
                'special_leave_type_id' => $leave['special_leave_type_id'],
                'request_id' => $leave['leave_request_id'],
                'request_status' => $leave['request_status'],
            ])
            ->values()
            ->all();

        return new TodaySummary(
            workDate: Carbon::parse($today)->toDateString(),
            status: (string) $day->status,
            plannedStartAt: $day->planned_start_at,
            plannedEndAt: $day->planned_end_at,
            breaks: $breaks,
            leaveSegments: $leaveSegments,
            leaves: $leaves,
        );
    }
}
