<?php

namespace Tests\Feature\Leave;

use App\Models\CompanyCalendar;
use App\Models\CompensatoryLeaveRequest;
use App\Models\EmployeeCalendarEntry;
use App\Models\PaidLeaveRequest;
use App\Models\SpecialLeaveRequest;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\WorkflowRequest;
use App\Models\WorkStyle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\CreatesSpecialLeaveTypes;
use Tests\TestCase;
use Tests\Support\GrantsApprovalPermission;

/**
 * 1回の申請の日数の上限(LeaveRequestDates::MAX_DATES = 40、勤務日の件数)。休暇3種(有給・特別休暇・代休)の
 * 全入口で41日は422になり、40日は通る。承認が必要な入口(ワークフローの下書き経由。Reactorで申請まで進む)と、
 * 承認が不要な入口の両方を確かめる。41日の拒否は申請の作成より前に行われ、何も記録されない。
 */
class LeaveRequestDatesLimitTest extends TestCase
{
    use GrantsApprovalPermission;
    use CreatesSpecialLeaveTypes;
    use RefreshDatabase;

    private const LIMIT_MESSAGE = '一度に申請できるのは40日までです。';

    /**
     * 2026-08-01 から連続する n 日。
     *
     * @return list<string>
     */
    private function consecutiveDates(int $count): array
    {
        return array_map(
            static fn (int $i): string => Carbon::parse('2026-08-01')->addDays($i)->toDateString(),
            range(0, $count - 1),
        );
    }

    /** 40日の申請を通すため、各日を勤務予定日にする(勤務予定日でない日は申請できない)。 */
    private function prepareWorkingDays(User $user, array $dates): void
    {
        $calendar = CompanyCalendar::query()->create(['name' => '2026年度', 'week_starts_on' => 1]);
        $calendar->years()->create(['fiscal_year' => 2026, 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'status' => 'published']);
        $workStyle = WorkStyle::query()->create([
            'code' => 'standard-'.$user->id, 'name' => '通常勤務', 'work_time_system' => 'fixed',
            'prescribed_daily_minutes' => 480, 'prescribed_weekly_minutes' => 2400,
            'default_start_time' => '09:00', 'default_end_time' => '18:00',
            'default_break_minutes' => 60, 'company_calendar_id' => $calendar->id, 'is_shift_based' => false,
        ]);

        foreach ($dates as $date) {
            EmployeeCalendarEntry::query()->create([
                'user_id' => $user->id, 'work_date' => $date, 'work_style_id' => $workStyle->id,
                'day_type' => 'weekday', 'is_working_day' => true, 'is_legal_holiday' => false, 'is_company_holiday' => false,
                'planned_start_at' => "{$date} 09:00:00", 'planned_end_at' => "{$date} 18:00:00",
                'planned_break_minutes' => 60,
            ]);
        }
    }

    private function assertNothingRecorded(): void
    {
        $this->assertSame(0, WorkflowRequest::query()->count());
        $this->assertSame(0, PaidLeaveRequest::query()->count());
        $this->assertSame(0, SpecialLeaveRequest::query()->count());
        $this->assertSame(0, CompensatoryLeaveRequest::query()->count());
    }

    // ---- 有給 ----

    public function test_paid_leave_rejects_41_days_on_the_direct_route(): void
    {
        SystemSetting::current()->update(['paid_leave_requires_approval' => false]);
        $employee = User::factory()->create();

        $this->actingAs($employee)->postJson('/api/paid-leave/requests', [
            'dates' => $this->consecutiveDates(41), 'leave_type' => 'full',
        ])->assertUnprocessable()->assertJsonPath('message', self::LIMIT_MESSAGE);

        $this->assertNothingRecorded();
    }

    public function test_paid_leave_rejects_41_days_through_the_workflow_draft(): void
    {
        $employee = User::factory()->create();
        $approver = $this->createApprover();

        $this->actingAs($employee)->postJson('/api/paid-leave/requests/workflow', [
            'dates' => $this->consecutiveDates(41), 'leave_type' => 'full', 'approver_user_id' => $approver->id,
        ])->assertUnprocessable()->assertJsonPath('message', self::LIMIT_MESSAGE);

        $this->assertNothingRecorded();
    }

    public function test_paid_leave_accepts_40_days_through_the_workflow_draft(): void
    {
        $employee = User::factory()->create();
        $approver = $this->createApprover();
        $dates = $this->consecutiveDates(40);
        $this->prepareWorkingDays($employee, $dates);

        $this->actingAs($employee)->postJson('/api/paid-leave/requests/workflow', [
            'dates' => $dates, 'leave_type' => 'full', 'approver_user_id' => $approver->id,
        ])->assertCreated()->assertJsonPath('status', 'submitted')->assertJsonPath('requested_days', 40);

        $this->assertSame(1, PaidLeaveRequest::query()->count());
    }

    // ---- 特別休暇 ----

    public function test_special_leave_rejects_41_days_on_the_direct_route(): void
    {
        SystemSetting::current()->update(['special_leave_requires_approval' => false]);
        $employee = User::factory()->create();
        $type = $this->createSpecialLeaveType(['name' => '誕生日休暇', 'is_active' => true]);

        $this->actingAs($employee)->postJson('/api/special-leave/requests', [
            'special_leave_type_id' => $type->id, 'dates' => $this->consecutiveDates(41), 'leave_type' => 'full',
        ])->assertUnprocessable()->assertJsonPath('message', self::LIMIT_MESSAGE);

        $this->assertNothingRecorded();
    }

    public function test_special_leave_rejects_41_days_through_the_workflow_draft(): void
    {
        $employee = User::factory()->create();
        $approver = $this->createApprover();
        $type = $this->createSpecialLeaveType(['name' => '誕生日休暇', 'is_active' => true]);

        $this->actingAs($employee)->postJson('/api/special-leave/requests/workflow', [
            'special_leave_type_id' => $type->id, 'dates' => $this->consecutiveDates(41), 'leave_type' => 'full',
            'approver_user_id' => $approver->id,
        ])->assertUnprocessable()->assertJsonPath('message', self::LIMIT_MESSAGE);

        $this->assertNothingRecorded();
    }

    // ---- 代休 ----

    public function test_compensatory_leave_rejects_41_days_on_the_direct_route(): void
    {
        SystemSetting::current()->update(['compensatory_leave_requires_approval' => false]);
        $employee = User::factory()->create();

        $this->actingAs($employee)->postJson('/api/compensatory-leave/requests', [
            'dates' => $this->consecutiveDates(41), 'leave_type' => 'full',
        ])->assertUnprocessable()->assertJsonPath('message', self::LIMIT_MESSAGE);

        $this->assertNothingRecorded();
    }

    public function test_compensatory_leave_rejects_41_days_through_the_workflow_draft(): void
    {
        $employee = User::factory()->create();
        $approver = $this->createApprover();

        $this->actingAs($employee)->postJson('/api/compensatory-leave/requests/workflow', [
            'dates' => $this->consecutiveDates(41), 'leave_type' => 'full', 'approver_user_id' => $approver->id,
        ])->assertUnprocessable()->assertJsonPath('message', self::LIMIT_MESSAGE);

        $this->assertNothingRecorded();
    }
}
