<?php

namespace Tests\Feature\CompensatoryLeave;

use App\Domain\Attendance\Aggregates\AttendanceMonthAggregate;
use App\Domain\EventSourcing\CommandBus;
use App\Domain\PaidLeaveAccount\Commands\GrantPaidLeave;
use App\Models\AttendanceDayLeave;
use App\Models\CompensatoryLeaveRequest;
use App\Models\CompensatoryLeaveUsage;
use App\Models\PaidLeaveRequest;
use App\Models\SpecialLeaveRequest;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\WorkflowRequest;
use App\Models\WorkStyle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\SpecialLeave\SpecialLeaveTestHelpers;
use Tests\Support\ApprovesWorkflowRequests;
use Tests\Support\CreatesSpecialLeaveTypes;
use Tests\Support\GrantsApprovalPermission;
use Tests\TestCase;

/**
 * 代休の重複・締め後の拒否と、他の休暇(有給・特別休暇)との同日の組み合わせ(変更セット 20261224-mcp-leave-requests
 * 決定7・8、受け入れ条件12)。直接の申請(承認不要の設定)と/workflow(承認が必要な設定)の両入口で、
 * 同日の二重申請と締め後・提出済みの月の申請が拒否され、どの文脈の状態も変わらないことを確かめる。
 *
 * 同じ日の代休の/workflowの重複は CompensatoryLeaveScenarioTest::test_a_same_day_conflict_is_rejected_and_no_context_changes で
 * 確かめているため、ここでは重複させない(直接の入口・他の休暇との組み合わせ・提出済み/締め後の直接の入口を確かめる)。
 *
 * 2026-08-08・08-15 の休日出勤を確定した代休(2件)を使い、申請日は 2026-09 の平日にする(8月は提出済みになるため)。
 */
class CompensatoryLeaveDuplicateAndClosedMonthTest extends TestCase
{
    use ApprovesWorkflowRequests;
    use CompensatoryLeaveTestHelpers;
    use CreatesSpecialLeaveTypes;
    use GrantsApprovalPermission;
    use RefreshDatabase;
    use SpecialLeaveTestHelpers;

    private function grantedEmployee(): array
    {
        $employee = User::factory()->create();
        $approver = $this->createApprover();
        $this->holidayWorkGrantedAndConfirmed($employee, ['2026-08-08', '2026-08-15']);

        return [$employee, $approver];
    }

    /** 9月の平日の勤務予定を作る(日付列はwhereDateで探す)。 */
    private function workingDay(User $employee, string $date): void
    {
        $this->makeCompensatoryWorkingDayShift($employee, WorkStyle::query()->firstOrFail(), $date);
    }

    private function directCompensatory(User $employee, string $date)
    {
        return $this->actingAs($employee)->postJson('/api/compensatory-leave/requests', [
            'target_date' => $date,
            'leave_type' => 'full',
        ]);
    }

    private function workflowCompensatory(User $employee, User $approver, string $date)
    {
        return $this->actingAs($employee)->postJson('/api/compensatory-leave/requests/workflow', [
            'target_date' => $date,
            'leave_type' => 'full',
            'approver_user_id' => $approver->id,
        ]);
    }

    private function countsOf(User $employee): array
    {
        return [
            'requests' => CompensatoryLeaveRequest::query()->where('user_id', $employee->id)->count(),
            'workflows' => WorkflowRequest::query()->where('subject_type', 'compensatory_leave_request')->count(),
            'leave_days' => AttendanceDayLeave::query()->where('user_id', $employee->id)->where('leave_kind', AttendanceDayLeave::KIND_COMPENSATORY)->count(),
            'usages' => CompensatoryLeaveUsage::query()->whereIn('compensatory_leave_request_id', CompensatoryLeaveRequest::query()->where('user_id', $employee->id)->pluck('id'))->count(),
        ];
    }

    public function test_a_retried_direct_request_on_the_same_day_is_rejected_and_nothing_changes(): void
    {
        [$employee] = $this->grantedEmployee();
        SystemSetting::current()->update(['compensatory_leave_requires_approval' => false]);
        $this->workingDay($employee, '2026-09-10');

        $this->directCompensatory($employee, '2026-09-10')->assertCreated()->assertJsonPath('status', 'approved');
        $before = $this->countsOf($employee);

        // クライアントの再試行(同じ申請)は二重申請にならず拒否される。
        $this->directCompensatory($employee, '2026-09-10')->assertStatus(422);

        $this->assertSame($before, $this->countsOf($employee));
        $this->assertSame(1, $before['requests']);
    }

    public function test_a_direct_request_on_a_submitted_or_closed_month_is_rejected(): void
    {
        [$employee, $approver] = $this->grantedEmployee();
        SystemSetting::current()->update(['compensatory_leave_requires_approval' => false]);

        // 8月は holidayWorkGrantedAndConfirmed で提出済み。8月の平日への直接の申請は拒否される。
        $this->workingDay($employee, '2026-08-12');
        $this->directCompensatory($employee, '2026-08-12')->assertStatus(422);

        // 9月を期間ロック(締め済み)にする。直接の申請も/workflowも拒否される。
        $this->workingDay($employee, '2026-09-14');
        AttendanceMonthAggregate::retrieve((string) Str::uuid())
            ->lock($employee->id, '2026-09-01', '2026-09-30', $approver->id)
            ->persist();

        $this->directCompensatory($employee, '2026-09-14')->assertStatus(422);
        SystemSetting::current()->update(['compensatory_leave_requires_approval' => true]);
        $this->workflowCompensatory($employee, $approver, '2026-09-14')->assertStatus(422);

        $this->assertSame(0, CompensatoryLeaveRequest::query()->where('user_id', $employee->id)->count());
        $this->assertSame(0, WorkflowRequest::query()->where('subject_type', 'compensatory_leave_request')->count());
        $this->assertSame(0, AttendanceDayLeave::query()->where('user_id', $employee->id)->where('leave_kind', AttendanceDayLeave::KIND_COMPENSATORY)->count());
    }

    public function test_a_compensatory_full_day_and_a_paid_full_day_on_the_same_day_are_rejected_in_both_orders(): void
    {
        [$employee, $approver] = $this->grantedEmployee();
        app(CommandBus::class)->dispatch(new GrantPaidLeave($employee->id, '2025-07-01', '2027-06-30', 10.0, null));
        $this->workingDay($employee, '2026-09-10');
        $this->workingDay($employee, '2026-09-11');

        // 有給が先に承認済みの日に代休(全休)は拒否される。
        $paidId = $this->actingAs($employee)->postJson('/api/paid-leave/requests/workflow', [
            'target_date' => '2026-09-10', 'leave_type' => 'full', 'approver_user_id' => $approver->id,
        ])->assertCreated()->json('id');
        $this->approveRequest('paid_leave', $paidId, $approver)->assertOk();
        $this->workflowCompensatory($employee, $approver, '2026-09-10')->assertStatus(422);

        // 代休が先に承認済みの日に有給(全休)は拒否される。
        $compId = $this->workflowCompensatory($employee, $approver, '2026-09-11')->assertCreated()->json('id');
        $this->approveRequest('compensatory_leave', $compId, $approver)->assertOk();
        $this->actingAs($employee)->postJson('/api/paid-leave/requests/workflow', [
            'target_date' => '2026-09-11', 'leave_type' => 'full', 'approver_user_id' => $approver->id,
        ])->assertStatus(422);

        $this->assertSame(1, PaidLeaveRequest::query()->where('user_id', $employee->id)->count());
        $this->assertSame(1, CompensatoryLeaveRequest::query()->where('user_id', $employee->id)->count());
        $this->assertSame(2, AttendanceDayLeave::query()->where('user_id', $employee->id)->whereIn('request_status', ['approved', 'submitted'])->count());
    }

    public function test_a_compensatory_full_day_and_a_special_leave_full_day_on_the_same_day_are_rejected_in_both_orders(): void
    {
        [$employee, $approver] = $this->grantedEmployee();
        $type = $this->createSpecialLeaveType(['name' => '誕生日休暇', 'is_active' => true]);
        $this->grantSpecialLeave([
            'user_id' => $employee->id, 'special_leave_type_id' => $type->id,
            'granted_on' => '2025-07-01', 'expires_on' => '2027-06-30', 'granted_days' => 10,
        ]);
        $this->workingDay($employee, '2026-09-10');
        $this->workingDay($employee, '2026-09-11');

        $specialId = $this->actingAs($employee)->postJson('/api/special-leave/requests/workflow', [
            'special_leave_type_id' => $type->id, 'target_date' => '2026-09-10', 'leave_type' => 'full', 'approver_user_id' => $approver->id,
        ])->assertCreated()->json('id');
        $this->approveRequest('special_leave', $specialId, $approver)->assertOk();
        $this->workflowCompensatory($employee, $approver, '2026-09-10')->assertStatus(422);

        $compId = $this->workflowCompensatory($employee, $approver, '2026-09-11')->assertCreated()->json('id');
        $this->approveRequest('compensatory_leave', $compId, $approver)->assertOk();
        $this->actingAs($employee)->postJson('/api/special-leave/requests/workflow', [
            'special_leave_type_id' => $type->id, 'target_date' => '2026-09-11', 'leave_type' => 'full', 'approver_user_id' => $approver->id,
        ])->assertStatus(422);

        $this->assertSame(1, SpecialLeaveRequest::query()->where('user_id', $employee->id)->count());
        $this->assertSame(1, CompensatoryLeaveRequest::query()->where('user_id', $employee->id)->count());
    }
}
