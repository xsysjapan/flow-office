<?php

namespace Tests\Feature\PaidLeaveAccount;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\PaidLeaveAccount\Commands\GrantPaidLeave;
use App\Models\CompanyCalendar;
use App\Models\EmployeeCalendarEntry;
use App\Models\PaidLeaveRequest;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\WorkStyle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ApprovesWorkflowRequests;
use Tests\Support\GrantsApprovalPermission;
use Tests\TestCase;

/**
 * 変更セット 20261224-mcp-leave-requests 決定7(MCPの休暇申請の前提): 有給の重複申請・締め後の申請は、
 * 直接申請・ワークフローのどちらの入口でもbackendが拒否する(MCPは拒否を前提に再試行しないため)。
 */
class PaidLeaveRequestPrerequisiteTest extends TestCase
{
    use ApprovesWorkflowRequests;
    use GrantsApprovalPermission;
    use RefreshDatabase;

    private function workingDay(User $user, string $date): void
    {
        $calendar = CompanyCalendar::query()->create(['name' => '2026年度', 'week_starts_on' => 1]);
        $calendar->years()->create(['fiscal_year' => 2026, 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'status' => 'published']);
        $workStyle = WorkStyle::query()->firstOrCreate(['code' => 'standard'], [
            'name' => '通常勤務', 'work_time_system' => 'fixed',
            'prescribed_daily_minutes' => 480, 'prescribed_weekly_minutes' => 2400,
            'default_start_time' => '09:00', 'default_end_time' => '18:00',
            'default_break_minutes' => 60, 'company_calendar_id' => $calendar->id, 'is_shift_based' => false,
        ]);
        EmployeeCalendarEntry::query()->create([
            'user_id' => $user->id, 'work_date' => $date, 'work_style_id' => $workStyle->id,
            'day_type' => 'weekday', 'is_working_day' => true, 'is_legal_holiday' => false, 'is_company_holiday' => false,
            'planned_start_at' => "{$date} 09:00:00", 'planned_end_at' => "{$date} 18:00:00", 'planned_break_minutes' => 60,
        ]);
    }

    private function employeeWithGrant(): User
    {
        $employee = User::factory()->create();
        app(CommandBus::class)->dispatch(new GrantPaidLeave($employee->id, '2025-07-01', '2027-06-30', 10.0, null));

        return $employee;
    }

    public function test_a_request_for_a_date_in_a_submitted_month_is_refused_on_the_workflow_and_direct_entrances(): void
    {
        $employee = $this->employeeWithGrant();
        $approver = $this->createApprover();
        $this->workingDay($employee, '2026-08-10');
        $this->workingDay($employee, '2026-08-11');
        SystemSetting::current()->update(['paid_leave_requires_approval' => false]);

        $this->actingAs($employee)->postJson('/api/attendance/months/2026-08/submit', [
            'approver_user_id' => $this->createApprover()->id,
        ])->assertSuccessful();

        $this->actingAs($employee)->postJson('/api/paid-leave/requests', ['target_date' => '2026-08-10', 'leave_type' => 'full'])
            ->assertStatus(422);
        SystemSetting::current()->update(['paid_leave_requires_approval' => true]);
        $this->actingAs($employee)->postJson('/api/paid-leave/requests/workflow', [
            'target_date' => '2026-08-11', 'leave_type' => 'full', 'approver_user_id' => $approver->id,
        ])->assertStatus(422);

        $this->assertSame(0, PaidLeaveRequest::query()->where('user_id', $employee->id)->count());
    }

    public function test_a_second_request_for_a_date_that_is_already_approved_is_refused(): void
    {
        $employee = $this->employeeWithGrant();
        $approver = $this->createApprover();
        $this->workingDay($employee, '2026-08-10');

        $requestId = $this->actingAs($employee)->postJson('/api/paid-leave/requests/workflow', [
            'target_date' => '2026-08-10', 'leave_type' => 'full', 'approver_user_id' => $approver->id,
        ])->assertCreated()->json('id');
        $this->approveRequest('paid_leave', $requestId, $approver)->assertOk();

        SystemSetting::current()->update(['paid_leave_requires_approval' => false]);
        $this->actingAs($employee)->postJson('/api/paid-leave/requests', ['target_date' => '2026-08-10', 'leave_type' => 'full'])
            ->assertStatus(422);

        $this->assertSame(1, PaidLeaveRequest::query()->where('user_id', $employee->id)->count());
    }
}
