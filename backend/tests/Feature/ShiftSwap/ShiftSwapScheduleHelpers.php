<?php

namespace Tests\Feature\ShiftSwap;

use App\Domain\Attendance\Aggregates\EmployeeCalendarEntryAggregate;
use App\Models\CompanyCalendar;
use App\Models\EmployeeCalendarEntry;
use App\Models\User;
use App\Models\WorkStyle;
use Illuminate\Support\Str;

/**
 * 振替休日と勤怠の連携のテストで共通に使う準備(固定勤務の働き方・勤務予定)。
 * 対象週は月曜始まりの 2026-08-10(月)〜2026-08-16(日)。2026-08-16(日)を法定休日にする。
 */
trait ShiftSwapScheduleHelpers
{
    private function swapWorkStyle(): WorkStyle
    {
        $calendar = CompanyCalendar::query()->create(['name' => '2026年度-'.Str::random(6), 'week_starts_on' => 1]);
        $calendar->years()->create(['fiscal_year' => 2026, 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'status' => 'published']);

        return WorkStyle::query()->create([
            'code' => 'fixed-'.Str::random(8), 'name' => '固定勤務', 'work_time_system' => WorkStyle::WORK_TIME_SYSTEM_FIXED,
            'prescribed_daily_minutes' => 480, 'prescribed_weekly_minutes' => 2400,
            'default_start_time' => '09:00', 'default_end_time' => '18:00',
            'default_break_minutes' => 60, 'company_calendar_id' => $calendar->id, 'is_shift_based' => false,
            'legal_holiday_rule' => WorkStyle::LEGAL_HOLIDAY_RULE_FOUR_WEEKS_FOUR_DAYS,
        ]);
    }

    /** 勤務予定(employee_calendar_entries)を、割当イベントを記録してProjectorに作らせる。 */
    private function assignSwapEntry(User $user, WorkStyle $workStyle, string $date, string $dayType, ?string $start = null, ?string $end = null): void
    {
        EmployeeCalendarEntryAggregate::retrieve((string) Str::uuid())->assign(
            userId: $user->id, workDate: $date, workStyleId: $workStyle->id, shiftPatternId: null,
            dayType: $dayType, isWorkingDay: $dayType === 'weekday',
            isLegalHoliday: $dayType === 'legal_holiday', isCompanyHoliday: $dayType === 'company_holiday',
            plannedStartAt: $start ? "{$date}T{$start}+09:00" : null, plannedEndAt: $end ? "{$date}T{$end}+09:00" : null,
            plannedBreakMinutes: 0, plannedBreakStartAt: null, plannedBreakEndAt: null,
            isPublished: true, isManuallyOverridden: false, assignedByUserId: $user->id,
        )->persist();
    }

    /** 平日(月〜金。1日400分)と法定休日(日曜 2026-08-16)の勤務予定を作る。 */
    private function swapWeek(User $user, WorkStyle $workStyle): void
    {
        foreach (['2026-08-10', '2026-08-11', '2026-08-12', '2026-08-13', '2026-08-14'] as $date) {
            $this->assignSwapEntry($user, $workStyle, $date, 'weekday', '09:00:00', '15:40:00');
        }

        $this->assignSwapEntry($user, $workStyle, '2026-08-16', 'legal_holiday');
    }

    private function entryOn(User $user, string $date): ?EmployeeCalendarEntry
    {
        return EmployeeCalendarEntry::query()->where('user_id', $user->id)->whereDate('work_date', $date)->first();
    }

    /** 振替休日を申請(承認が必要な設定の画面と同じAPI)して申請IDを返す。 */
    private function requestSwap(User $employee, User $approver, string $targetDate, string $substituteDate): string
    {
        return $this->actingAs($employee)->postJson('/api/shift-swap/requests/workflow', [
            'target_date' => $targetDate,
            'substitute_date' => $substituteDate,
            'approver_user_id' => $approver->id,
        ])->assertCreated()->json('id');
    }
}
