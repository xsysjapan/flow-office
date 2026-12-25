<?php

namespace Tests\Feature\ShiftSwap;

use App\Models\AttendanceDayLeave;
use App\Models\PaidLeaveRequest;
use App\Models\ShiftSwapRequest;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\WorkflowRequest;
use App\Models\WorkStyle;
use App\Domain\EventSourcing\CommandBus;
use App\Domain\PaidLeaveAccount\Commands\GrantPaidLeave;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\CompensatoryLeave\CompensatoryLeaveTestHelpers;
use Tests\Support\ApprovesWorkflowRequests;
use Tests\Support\GrantsApprovalPermission;
use Tests\TestCase;

/**
 * 振替休日の同日の重複と、提出済み・締め済みの月の日付の申請拒否(変更セット 20261224-mcp-leave-requests
 * 決定7・8、受け入れ条件12)。直接の申請(承認不要の設定)と/workflow(承認が必要な設定)の両入口で確かめる。
 *
 * 対象週は 2026-08-10(月)〜08-16(日)。08-16 が法定休日(振替の対象日の候補)、08-10〜08-14 が平日(振替先の候補)。
 * 08-15(土)は会社の休日として追加する(振替の別の休日の候補にする)。
 */
class ShiftSwapDuplicateAndClosedMonthTest extends TestCase
{
    use ApprovesWorkflowRequests;
    use CompensatoryLeaveTestHelpers;
    use GrantsApprovalPermission;
    use RefreshDatabase;
    use ShiftSwapScheduleHelpers;

    /** @return array{0: User, 1: User, 2: WorkStyle} */
    private function employeeWithWeek(): array
    {
        $employee = User::factory()->create();
        $approver = $this->createApprover();
        $workStyle = $this->swapWorkStyle();
        $this->swapWeek($employee, $workStyle);
        $this->assignSwapEntry($employee, $workStyle, '2026-08-15', 'company_holiday');

        return [$employee, $approver, $workStyle];
    }

    private function swapCount(User $employee): int
    {
        return ShiftSwapRequest::query()->where('user_id', $employee->id)->count();
    }

    private function paidLeaveCount(User $employee): int
    {
        return PaidLeaveRequest::query()->where('user_id', $employee->id)->count();
    }

    public function test_a_retried_swap_and_a_swap_on_the_same_pending_date_are_rejected_on_the_workflow(): void
    {
        [$employee, $approver] = $this->employeeWithWeek();
        $this->requestSwap($employee, $approver, '2026-08-16', '2026-08-13');
        $before = $this->swapCount($employee);

        // 再試行(同じ申請): 対象日 08-16 が申請中。
        $this->actingAs($employee)->postJson('/api/shift-swap/requests/workflow', [
            'target_date' => '2026-08-16', 'substitute_date' => '2026-08-13', 'approver_user_id' => $approver->id,
        ])->assertStatus(422);

        // 別の休日(08-15)と、申請中の振替先日(08-13)の組み合わせも拒否される。
        $this->actingAs($employee)->postJson('/api/shift-swap/requests/workflow', [
            'target_date' => '2026-08-15', 'substitute_date' => '2026-08-13', 'approver_user_id' => $approver->id,
        ])->assertStatus(422);

        $this->assertSame($before, $this->swapCount($employee));
        $this->assertSame(1, WorkflowRequest::query()->where('subject_type', 'shift_swap_request')->count());
    }

    public function test_a_swap_is_rejected_when_a_paid_leave_is_already_on_the_substitute_date(): void
    {
        [$employee, $approver] = $this->employeeWithWeek();
        app(CommandBus::class)->dispatch(new GrantPaidLeave($employee->id, '2025-07-01', '2027-06-30', 10.0, null));
        $paidId = $this->actingAs($employee)->postJson('/api/paid-leave/requests/workflow', [
            'target_date' => '2026-08-12', 'leave_type' => 'full', 'approver_user_id' => $approver->id,
        ])->assertCreated()->json('id');
        $this->approveRequest('paid_leave', $paidId, $approver)->assertOk();

        $this->actingAs($employee)->postJson('/api/shift-swap/requests/workflow', [
            'target_date' => '2026-08-16', 'substitute_date' => '2026-08-12', 'approver_user_id' => $approver->id,
        ])->assertStatus(422);

        $this->assertSame(0, $this->swapCount($employee));
        $this->assertSame(1, $this->paidLeaveCount($employee));
    }

    public function test_a_paid_leave_on_the_substitute_date_of_a_pending_swap_is_rejected_and_nothing_changes(): void
    {
        [$employee, $approver] = $this->employeeWithWeek();
        app(CommandBus::class)->dispatch(new GrantPaidLeave($employee->id, '2025-07-01', '2027-06-30', 10.0, null));
        $this->requestSwap($employee, $approver, '2026-08-16', '2026-08-12');

        $this->actingAs($employee)->postJson('/api/paid-leave/requests/workflow', [
            'target_date' => '2026-08-12', 'leave_type' => 'full', 'approver_user_id' => $approver->id,
        ])->assertStatus(422);

        $this->assertSame(0, $this->paidLeaveCount($employee));
        $this->assertSame(0, AttendanceDayLeave::query()->where('user_id', $employee->id)->where('leave_kind', AttendanceDayLeave::KIND_PAID)->count());
    }

    public function test_a_swap_and_a_compensatory_leave_on_the_same_day_are_rejected_in_both_orders(): void
    {
        [$employee, $approver, $workStyle] = $this->employeeWithWeek();
        // 代休の原資は7月の休日出勤(7月の提出で確定。8月は振替の検証に使うため提出しない)。
        $this->enableCompensatoryLeave();
        $this->makeCompensatoryHolidayShift($employee, $workStyle, '2026-07-18');
        $this->recordCompensatoryAttendance($employee, '2026-07-18', '09:00', '17:00', [
            ['start' => '2026-07-18T12:00:00+09:00', 'end' => '2026-07-18T13:00:00+09:00'],
        ]);
        $this->actingAs($employee)->postJson('/api/attendance/months/2026-07/submit', [
            'approver_user_id' => $approver->id,
        ])->assertSuccessful();

        // 代休が先に承認済みの日(08-12)を振替先日にする振替は拒否される。
        $compId = $this->actingAs($employee)->postJson('/api/compensatory-leave/requests/workflow', [
            'target_date' => '2026-08-12', 'leave_type' => 'full', 'approver_user_id' => $approver->id,
        ])->assertCreated()->json('id');
        $this->approveRequest('compensatory_leave', $compId, $approver)->assertOk();
        $this->actingAs($employee)->postJson('/api/shift-swap/requests/workflow', [
            'target_date' => '2026-08-16', 'substitute_date' => '2026-08-12', 'approver_user_id' => $approver->id,
        ])->assertStatus(422);

        $this->assertSame(0, $this->swapCount($employee));
    }

    public function test_a_swap_on_a_submitted_month_is_rejected_on_the_workflow_and_direct_entrances(): void
    {
        [$employee, $approver] = $this->employeeWithWeek();
        $this->actingAs($employee)->postJson('/api/attendance/months/2026-08/submit', [
            'approver_user_id' => $approver->id,
        ])->assertSuccessful();

        $this->actingAs($employee)->postJson('/api/shift-swap/requests/workflow', [
            'target_date' => '2026-08-16', 'substitute_date' => '2026-08-13', 'approver_user_id' => $approver->id,
        ])->assertStatus(422);

        SystemSetting::current()->update(['shift_swap_requires_approval' => false]);
        $this->actingAs($employee)->postJson('/api/shift-swap/requests', [
            'target_date' => '2026-08-16', 'substitute_date' => '2026-08-13',
        ])->assertStatus(422);

        $this->assertSame(0, $this->swapCount($employee));
        $this->assertSame(0, WorkflowRequest::query()->where('subject_type', 'shift_swap_request')->count());
    }
}
