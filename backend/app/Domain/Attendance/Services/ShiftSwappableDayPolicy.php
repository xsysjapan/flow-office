<?php

namespace App\Domain\Attendance\Services;

use App\Domain\EventSourcing\Exceptions\DomainRuleException;
use App\Models\AttendanceDay;

/**
 * 振替休日の入れ替えの対象にできる日かの判定(勤務実績が無く、編集可能であること)。
 * 申請時(RequestShiftSwapHandler)と承認時(SwapEmployeeScheduleHandler。勤怠文脈)で同じ判定を使う。
 * 勤怠日(attendance_days)・締め判定は勤怠文脈のものなので、判定は勤怠文脈のクラスに置く。
 */
class ShiftSwappableDayPolicy
{
    public function __construct(private readonly AttendanceEditGuard $guard) {}

    /**
     * 既に勤務実績がある、または編集不可(締め後・提出済み以降の月次等)の日は振替対象にできない
     * (EditEmployeeCalendarEntryHandlerと同じ考え方)。
     *
     * @throws DomainRuleException
     */
    public function assertSwappable(string $userId, string $date): void
    {
        $day = AttendanceDay::query()
            ->where('user_id', $userId)
            ->whereDate('work_date', $date)
            ->first();

        if ($day?->actual_start_at !== null) {
            throw new DomainRuleException('既に勤務実績がある日を振替対象にすることはできません。');
        }

        $this->guard->assertMutable($day, $userId, $date);
    }
}
