<?php

namespace Tests\Feature\Attendance;

use App\Models\AttendanceMonth;
use App\Models\AttendanceMonthStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\ApprovesWorkflowRequests;
use Tests\Support\GrantsApprovalPermission;
use Tests\TestCase;

/**
 * 月次勤怠の申請(subject_type=attendance_month)を、承認者本人の連携(限定トークン)から承認・差戻しすると、
 * 業務側の月次勤怠の状態まで進むことを確かめる(変更セット 20261224-mcp-approvals 受け入れ条件9)。
 * 承認の判定と連鎖(月次の確定)は従来どおりbackendが行う。
 */
class AttendanceMonthApprovalByLinkedTokenTest extends TestCase
{
    use ApprovesWorkflowRequests;
    use GrantsApprovalPermission;
    use RefreshDatabase;

    /** 社員が当月の勤怠を入れ、承認者を指定して月次を提出する。 */
    private function submittedMonth(User $employee, User $approver): AttendanceMonth
    {
        $yearMonth = Carbon::today($employee->timezone)->format('Y-m');
        $this->actingAs($employee)->postJson('/api/attendance/clock-in')->assertSuccessful();
        $this->actingAs($employee)->postJson('/api/attendance/clock-out')->assertSuccessful();
        $this->actingAs($employee)->postJson("/api/attendance/months/{$yearMonth}/submit", ['approver_user_id' => $approver->id])
            ->assertSuccessful();
        $this->app['auth']->forgetGuards();

        return AttendanceMonth::query()->where('user_id', $employee->id)->where('year_month', $yearMonth)->firstOrFail();
    }

    /** 承認者本人の限定トークン(連携)で呼ぶ。 */
    private function asToken(User $user, array $abilities): static
    {
        $plain = $user->createToken('test', $abilities)->plainTextToken;
        $this->app['auth']->forgetGuards();

        return $this->withToken($plain);
    }

    public function test_the_approver_sees_the_submitted_month_in_the_pending_list_through_the_read_token(): void
    {
        $employee = User::factory()->create();
        $approver = User::factory()->create();
        $this->grantApprovalPermission($approver, 'approval_task');
        $month = $this->submittedMonth($employee, $approver);
        $workflowRequestId = $this->workflowRequestIdFor('attendance_month', $month->id);

        $this->asToken($approver, ['approvals:self:read'])->getJson('/api/workflow-requests/to-approve')
            ->assertOk()
            ->assertJsonFragment(['id' => $workflowRequestId]);
    }

    public function test_the_approver_approves_the_month_through_the_linked_token_and_the_month_becomes_approved(): void
    {
        $employee = User::factory()->create();
        $approver = User::factory()->create();
        $this->grantApprovalPermission($approver, 'approval_task');
        $month = $this->submittedMonth($employee, $approver);
        $workflowRequestId = $this->workflowRequestIdFor('attendance_month', $month->id);

        $this->asToken($approver, ['approvals:self:decide'])->postJson("/api/workflow-requests/{$workflowRequestId}/approve")
            ->assertOk()->assertJsonPath('status', 'approved');

        $this->assertSame(AttendanceMonthStatus::APPROVED, $month->fresh()->status);
    }

    public function test_the_approver_returns_the_month_through_the_linked_token_and_the_month_becomes_returned(): void
    {
        $employee = User::factory()->create();
        $approver = User::factory()->create();
        $this->grantApprovalPermission($approver, 'approval_task');
        $month = $this->submittedMonth($employee, $approver);
        $workflowRequestId = $this->workflowRequestIdFor('attendance_month', $month->id);

        $this->asToken($approver, ['approvals:self:decide'])
            ->postJson("/api/workflow-requests/{$workflowRequestId}/return", ['comment' => '打刻を確認してください'])
            ->assertOk()->assertJsonPath('status', 'returned');

        $this->assertSame(AttendanceMonthStatus::RETURNED, $month->fresh()->status);
    }

    public function test_a_linked_token_without_the_decide_ability_cannot_approve_the_month(): void
    {
        $employee = User::factory()->create();
        $approver = User::factory()->create();
        $this->grantApprovalPermission($approver, 'approval_task');
        $month = $this->submittedMonth($employee, $approver);
        $workflowRequestId = $this->workflowRequestIdFor('attendance_month', $month->id);

        $this->asToken($approver, ['approvals:self:read'])->postJson("/api/workflow-requests/{$workflowRequestId}/approve")
            ->assertForbidden();

        $this->assertSame(AttendanceMonthStatus::SUBMITTED, $month->fresh()->status);
    }
}
