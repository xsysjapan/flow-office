<?php

namespace Tests\Feature\PaidLeaveAccount;

use App\Domain\PaidLeaveAccount\Aggregates\PaidLeaveAccountAggregate;
use App\Models\CompanyCalendar;
use App\Models\EmployeeCalendarEntry;
use App\Models\PaidLeaveGrant;
use App\Models\Role;
use App\Models\User;
use App\Models\WorkStyle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ApprovesWorkflowRequests;
use Tests\TestCase;
use Tests\Support\GrantsApprovalPermission;

/**
 * UC-P007: 有給履歴を確認する。stored_events(EventStore)を正として、
 * 付与・申請・承認・消化のイベントを時系列で確認できることを検証する。
 */
class PaidLeaveHistoryTest extends TestCase
{
    use GrantsApprovalPermission;
    use ApprovesWorkflowRequests;
    use RefreshDatabase;

    private function createWorkingDayShift(User $user, string $date): void
    {
        $calendar = CompanyCalendar::query()->create(['name' => '2026年度', 'week_starts_on' => 1]);
        $calendar->years()->create(['fiscal_year' => 2026, 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'status' => 'published']);
        $workStyle = WorkStyle::query()->create([
            'code' => 'standard-'.$user->id, 'name' => '通常勤務', 'work_time_system' => 'fixed',
            'prescribed_daily_minutes' => 480, 'prescribed_weekly_minutes' => 2400,
            'default_start_time' => '09:00', 'default_end_time' => '18:00',
            'default_break_minutes' => 60, 'company_calendar_id' => $calendar->id, 'is_shift_based' => false,
        ]);
        EmployeeCalendarEntry::query()->create([
            'user_id' => $user->id, 'work_date' => $date, 'work_style_id' => $workStyle->id,
            'day_type' => 'weekday', 'is_working_day' => true, 'is_legal_holiday' => false, 'is_company_holiday' => false,
            'planned_start_at' => "{$date} 09:00:00", 'planned_end_at' => "{$date} 18:00:00",
            'planned_break_minutes' => 60,
        ]);
    }

    public function test_an_employee_can_see_their_own_history_in_chronological_order(): void
    {
        $employee = User::factory()->create();
        $approver = $this->createApprover();
        $hr = User::factory()->create();
        $this->assignRole($hr, Role::query()->create(['code' => Role::HR_STAFF, 'name' => '人事担当者']));
        $this->createWorkingDayShift($employee, '2026-08-10');

        $this->actingAs($hr)->postJson('/api/paid-leave/grants', [
            'user_id' => $employee->id,
            'granted_on' => '2025-07-01',
            'expires_on' => '2027-06-30',
            'granted_days' => 10,
            'grant_reason' => '初回付与',
        ])->assertCreated();

        $requestId = $this->actingAs($employee)->postJson('/api/paid-leave/requests/workflow', [
            'target_date' => '2026-08-10',
            'leave_type' => 'full',
            'approver_user_id' => $approver->id,
        ])->assertCreated()->json('id');

        $this->approveRequest('paid_leave', $requestId, $approver)->assertOk();

        $response = $this->actingAs($employee)->getJson('/api/paid-leave/history/mine');
        $response->assertOk();

        // 付与・消化は口座集約(userId)、申請の状態は有給申請集約(申請ID)のイベントとして記録される。
        $eventTypes = collect($response->json())->pluck('event_type')->all();
        $this->assertSame(
            [
                'paid_leave_account.usage_allocated',
                'paid_leave_account.usage_confirmed',
                'paid_leave_request.approved',
                'paid_leave_account.usage_designated',
                'paid_leave_request.shared',
                'paid_leave_request.requested',
                'paid_leave_account.grant_created',
            ],
            $eventTypes,
        );

        $designatedEvent = collect($response->json())->firstWhere('event_type', 'paid_leave_account.usage_designated');
        $this->assertEquals(1.0, $designatedEvent['payload']['used_days']);
        $this->assertSame('full', $designatedEvent['payload']['usage_type']);
    }

    public function test_an_employee_cannot_see_another_employees_history(): void
    {
        $employee = User::factory()->create();
        $other = User::factory()->create();

        $this->actingAs($employee)->getJson("/api/paid-leave/history/user/{$other->id}")->assertForbidden();
    }

    public function test_admin_and_hr_staff_can_see_any_employees_history(): void
    {
        $employee = User::factory()->create();
        $admin = User::factory()->create();
        $this->assignRole($admin, Role::query()->create(['code' => Role::ADMIN, 'name' => '管理者']));
        $hr = User::factory()->create();
        $this->assignRole($hr, Role::query()->create(['code' => Role::HR_STAFF, 'name' => '人事担当者']));

        // Command経由ではなく、Projectionへ直接rowを作成する(イベントを発行しない)。
        PaidLeaveGrant::query()->create([
            'user_id' => $employee->id, 'granted_on' => '2025-07-01', 'expires_on' => '2027-06-30',
            'granted_days' => 10, 'used_days' => 0, 'remaining_days' => 10,
        ]);

        $this->actingAs($admin)->getJson("/api/paid-leave/history/user/{$employee->id}")
            ->assertOk()
            ->assertJsonCount(0);

        // 手動DB作成(コマンド経由でない)にはイベントが無いため0件だが、権限自体は通ることを確認する。
        $this->actingAs($hr)->getJson("/api/paid-leave/history/user/{$employee->id}")->assertOk();
    }

    public function test_history_only_includes_events_for_the_target_user(): void
    {
        $employee = User::factory()->create();
        $other = User::factory()->create();
        $hr = User::factory()->create();
        $this->assignRole($hr, Role::query()->create(['code' => Role::HR_STAFF, 'name' => '人事担当者']));

        $this->actingAs($hr)->postJson('/api/paid-leave/grants', [
            'user_id' => $employee->id,
            'granted_on' => '2025-07-01', 'expires_on' => '2027-06-30', 'granted_days' => 10,
        ])->assertCreated();
        $this->actingAs($hr)->postJson('/api/paid-leave/grants', [
            'user_id' => $other->id,
            'granted_on' => '2025-07-01', 'expires_on' => '2027-06-30', 'granted_days' => 5,
        ])->assertCreated();

        $response = $this->actingAs($employee)->getJson('/api/paid-leave/history/mine');
        $response->assertOk();
        $this->assertCount(1, $response->json());
        // 有給口座の集約は社員IDから派生した別のストリーム。対象社員のイベントであることは、
        // aggregate_id(口座の集約ID)とpayloadのuser_idで確認する。
        $this->assertEquals(PaidLeaveAccountAggregate::streamIdFor($employee->id), $response->json()[0]['aggregate_id']);
        $this->assertEquals($employee->id, $response->json()[0]['payload']['user_id']);
        $this->assertEquals(10.0, $response->json()[0]['payload']['granted_days']);
    }
}
