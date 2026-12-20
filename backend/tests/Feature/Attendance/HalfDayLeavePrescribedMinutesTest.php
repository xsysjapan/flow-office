<?php

namespace Tests\Feature\Attendance;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\PaidLeaveAccount\Commands\GrantPaidLeave;
use App\Domain\SpecialLeave\Commands\RequestSpecialLeave;
use App\Models\AttendanceDay;
use App\Models\AttendanceDayStatus;
use App\Models\EmployeeCalendarEntry;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\WorkStyle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use Tests\Support\CreatesSpecialLeaveTypes;
use Tests\Support\GrantsApprovalPermission;

/**
 * 半休の日も保存する所定労働時間(prescribed_work_minutes)はPのまま減らさない。残業・5区分の判定基準のみ
 * P/2(LeaveCalculationInput::workBaselineMinutes。AttendanceCalculator参照)。
 * 休暇は休暇申請のイベント(有給は申請API、特別休暇は申請集約)で作り、休暇ビューから計算に読まれることを確認する
 * (work_typeの休暇値は計算に使わない)。.claude/skills/attendance-calc-review 参照。
 */
class HalfDayLeavePrescribedMinutesTest extends TestCase
{
    use GrantsApprovalPermission;
    use CreatesSpecialLeaveTypes;

    use RefreshDatabase;

    private function makeWorkStyle(int $prescribedDailyMinutes = 480): WorkStyle
    {
        return WorkStyle::query()->create([
            'code' => 'fixed-'.uniqid(), 'name' => '通常勤務', 'work_time_system' => WorkStyle::WORK_TIME_SYSTEM_FIXED,
            'prescribed_daily_minutes' => $prescribedDailyMinutes, 'prescribed_weekly_minutes' => $prescribedDailyMinutes * 5,
            'default_break_minutes' => 60, 'is_shift_based' => false,
        ]);
    }

    /**
     * 休暇を休暇申請のイベントとして記録する。$kind は paid(有給)または special(特別休暇)、$unit は
     * full / am_half / pm_half / hourly。
     */
    private function applyLeave(User $user, string $workDate, string $kind, string $unit, ?float $hours = null): void
    {
        $approver = $this->createApprover();

        if ($kind === 'paid') {
            app(CommandBus::class)->dispatch(new GrantPaidLeave($user->id, '2025-07-01', '2027-06-30', 10.0, null));

            $this->actingAs($user)->postJson('/api/paid-leave/requests/workflow', [
                'target_date' => $workDate,
                'leave_type' => $unit,
                'hours' => $hours,
                'approver_user_id' => $approver->id,
            ])->assertCreated();

            return;
        }

        $type = $this->createSpecialLeaveType(['name' => 'テスト休暇'.uniqid(), 'is_active' => true]);
        // 申請のCommand経由で申請する(休暇ビューは申請のイベントから作られ、勤怠日は勤怠のReactorが作る)。
        // 利用者の操作の直接の申請は承認不要の設定でだけ受け付けられる(承認が必要な設定では拒否される)。
        SystemSetting::current()->update(['special_leave_requires_approval' => false]);
        app(CommandBus::class)->dispatch(new RequestSpecialLeave(
            userId: $user->id,
            specialLeaveTypeId: $type->id,
            dates: [$workDate],
            leaveType: $unit,
            hours: $hours,
            approverUserId: $approver->id,
            reason: null,
        ));
    }

    private function recordDay(
        User $user,
        WorkStyle $workStyle,
        string $workDate,
        ?string $actualStart,
        ?string $actualEnd,
        ?string $leaveKind,
        ?string $leaveUnit = null,
        ?float $leaveHours = null,
    ): AttendanceDay {
        $shift = EmployeeCalendarEntry::query()->create([
            'user_id' => $user->id, 'work_date' => $workDate, 'work_style_id' => $workStyle->id,
            'day_type' => 'weekday', 'is_working_day' => true, 'is_legal_holiday' => false,
            'is_company_holiday' => false, 'planned_break_minutes' => 60,
        ]);

        $day = AttendanceDay::query()->create([
            'user_id' => $user->id, 'work_date' => $workDate, 'calendar_entry_id' => $shift->id,
            'status' => AttendanceDayStatus::NOT_STARTED, 'source' => 'manual', 'utc_offset_minutes' => 540,
        ]);

        if ($leaveKind !== null && $leaveUnit !== null) {
            $this->applyLeave($user, $workDate, $leaveKind, $leaveUnit, $leaveHours);
        }

        $payload = [
            'work_type' => null,
            'reason' => 'テストデータ投入',
        ];
        if ($actualStart !== null && $actualEnd !== null) {
            $payload['actual_start_at'] = "{$workDate}T{$actualStart}:00+09:00";
            $payload['actual_end_at'] = "{$workDate}T{$actualEnd}:00+09:00";
        }

        $this->actingAs($user)->putJson("/api/attendance/days/{$day->id}", $payload)->assertOk();

        return $day->refresh();
    }

    public function test_special_leave_pm_half_keeps_the_full_prescribed_work_minutes(): void
    {
        $workStyle = $this->makeWorkStyle(480);
        $user = User::factory()->create();

        $day = $this->recordDay($user, $workStyle, '2026-08-03', '09:00', '12:00', 'special', 'pm_half');

        $response = $this->actingAs($user)->getJson("/api/attendance/days/{$day->id}")->assertOk();

        $this->assertSame(480, $response->json('calculation.prescribed_work_minutes'));
        $this->assertSame(180, $response->json('calculation.work_minutes'));
        // 3時間しか働いていないため、半分の所定(240分)にも届かず残業は発生しない。
        $this->assertSame(0, $response->json('calculation.statutory_within_overtime_minutes'));
        $this->assertSame(0, $response->json('calculation.statutory_excess_overtime_minutes'));
    }

    public function test_paid_leave_am_half_keeps_the_full_prescribed_work_minutes(): void
    {
        $workStyle = $this->makeWorkStyle(480);
        $user = User::factory()->create();

        $day = $this->recordDay($user, $workStyle, '2026-08-03', '13:00', '17:00', 'paid', 'am_half');

        $response = $this->actingAs($user)->getJson("/api/attendance/days/{$day->id}")->assertOk();

        $this->assertSame(480, $response->json('calculation.prescribed_work_minutes'));
        $this->assertSame(240, $response->json('calculation.work_minutes'));
        $this->assertSame(0, $response->json('calculation.statutory_within_overtime_minutes'));
        $this->assertSame(0, $response->json('calculation.statutory_excess_overtime_minutes'));
    }

    /**
     * 半休の日に残り半日を超えて働くと、超えた分は所定外になる(判定の基準は従来どおり P/2)。
     * 保存する prescribed_work_minutes が P になっても5区分・残業の値は変わらないことの確認。
     */
    public function test_am_half_day_with_extended_work_keeps_the_half_baseline_for_overtime_and_categories(): void
    {
        $workStyle = $this->makeWorkStyle(480);
        $user = User::factory()->create();

        $day = $this->recordDay($user, $workStyle, '2026-08-03', '13:00', '18:00', 'paid', 'am_half');

        $response = $this->actingAs($user)->getJson("/api/attendance/days/{$day->id}")->assertOk();

        $this->assertSame(480, $response->json('calculation.prescribed_work_minutes'));
        $this->assertSame(300, $response->json('calculation.work_minutes'));
        $this->assertSame(240, $response->json('calculation.prescribed_statutory_within_work_minutes'));
        $this->assertSame(60, $response->json('calculation.non_prescribed_statutory_within_work_minutes'));
        $this->assertSame(0, $response->json('calculation.prescribed_statutory_excess_work_minutes'));
        $this->assertSame(0, $response->json('calculation.non_prescribed_statutory_excess_work_minutes'));
        $this->assertSame(60, $response->json('calculation.statutory_within_overtime_minutes'));
        $this->assertSame(0, $response->json('calculation.statutory_excess_overtime_minutes'));
    }

    /**
     * 半休+残り半日の欠勤の日は、終日欠勤(absence_days)に数えない(保存値Pに対して欠勤が半分のため)。
     */
    public function test_half_day_leave_with_the_remaining_half_absent_is_not_an_absence_day(): void
    {
        $workStyle = $this->makeWorkStyle(480);
        $user = User::factory()->create();

        $day = $this->recordDay($user, $workStyle, '2026-08-03', null, null, 'paid', 'am_half');
        // 午後の半日(13:00-17:00 = 240分)を欠勤として処理する。
        $this->actingAs($user)->putJson("/api/attendance/days/{$day->id}", [
            'work_type' => null,
            'reason' => 'テストデータ投入',
            'leave_segments' => [[
                'start' => '2026-08-03T13:00:00+09:00', 'end' => '2026-08-03T17:00:00+09:00',
            ]],
        ])->assertOk();

        $response = $this->actingAs($user)->getJson("/api/attendance/days/{$day->id}")->assertOk();
        $this->assertSame(240, $response->json('calculation.absence_minutes'));
        $this->assertSame(480, $response->json('calculation.prescribed_work_minutes'));

        $totals = $this->actingAs($user)->getJson('/api/attendance/months/2026-08')->assertOk()
            ->json('monthly_calculation_totals');
        $this->assertSame(240, $totals['absence_minutes']);
        $this->assertEquals(0, $totals['absence_days']);
    }

    public function test_full_day_leave_keeps_the_full_prescribed_work_minutes(): void
    {
        $workStyle = $this->makeWorkStyle(480);
        $user = User::factory()->create();

        $day = $this->recordDay($user, $workStyle, '2026-08-03', null, null, 'special', 'full');

        $response = $this->actingAs($user)->getJson("/api/attendance/days/{$day->id}")->assertOk();

        $this->assertSame(480, $response->json('calculation.prescribed_work_minutes'));
    }

    public function test_an_ordinary_working_day_keeps_the_full_prescribed_work_minutes(): void
    {
        $workStyle = $this->makeWorkStyle(480);
        $user = User::factory()->create();

        $day = $this->recordDay($user, $workStyle, '2026-08-03', '09:00', '18:00', null);

        $response = $this->actingAs($user)->getJson("/api/attendance/days/{$day->id}")->assertOk();

        $this->assertSame(480, $response->json('calculation.prescribed_work_minutes'));
    }

    public function test_hourly_leave_keeps_the_full_prescribed_work_minutes(): void
    {
        $workStyle = $this->makeWorkStyle(480);
        $user = User::factory()->create();

        $day = $this->recordDay($user, $workStyle, '2026-08-03', '09:00', '18:00', 'paid', 'hourly', 2.0);

        $response = $this->actingAs($user)->getJson("/api/attendance/days/{$day->id}")->assertOk();

        $this->assertSame(480, $response->json('calculation.prescribed_work_minutes'));
    }

    /**
     * 月次確認画面の集計(MonthlyOvertimeCalculator::calculateCategoryTotals)の
     * prescribed_work_minutes合計に、半休日もPのまま合算されることを確認する。
     */
    public function test_monthly_totals_sum_the_full_prescribed_minutes_for_a_half_day_leave_day(): void
    {
        $workStyle = $this->makeWorkStyle(480);
        $user = User::factory()->create();

        $this->recordDay($user, $workStyle, '2026-08-03', '09:00', '18:00', null);
        $this->recordDay($user, $workStyle, '2026-08-04', '09:00', '12:00', 'special', 'pm_half');

        $response = $this->actingAs($user)->getJson('/api/attendance/months/2026-08')->assertOk();
        $totals = $response->json('monthly_calculation_totals');

        $this->assertSame(480 + 480, $totals['prescribed_work_minutes']);
    }
}
