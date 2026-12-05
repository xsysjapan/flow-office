<?php

namespace Tests\Feature\Workflow;

use App\Domain\Attendance\Events\AttendanceMonthShared;
use App\Domain\Attendance\Events\AttendanceMonthSubmitted;
use App\Domain\Attendance\Projectors\AttendanceMonthProjector;
use App\Domain\ExpenseClaim\Events\ExpenseClaimShared;
use App\Domain\ExpenseClaim\Events\ExpenseClaimSubmitted;
use App\Domain\ExpenseClaim\Projectors\ExpenseClaimProjector;
use App\Domain\Workflow\Events\WorkflowRequestSubmitted;
use App\Domain\Workflow\Projectors\WorkflowRequestProjector;
use App\Models\AttendanceMonth;
use App\Models\EntityShare;
use App\Models\ExpenseCategory;
use App\Models\ExpenseClaim;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\WorkflowRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\EventSourcing\StoredEvents\Models\EloquentStoredEvent;
use Tests\Feature\CompensatoryLeave\CompensatoryLeaveTestHelpers;
use Tests\Support\CreatesSpecialLeaveTypes;
use Tests\Support\GrantsApprovalPermission;
use Tests\TestCase;

/**
 * 承認要否の判定は提出Handlerが行う(変更セット20261205-approval-requirement-in-handlers)。
 * Controllerは設定を読まず、承認要で承認者なしは422、承認不要は承認者なし(null)で提出と同時に承認済みになる。
 * 状態は全てAPI経由で作る(ReadModelへ直接書かない)。
 */
class ApprovalRequirementInHandlersTest extends TestCase
{
    use CompensatoryLeaveTestHelpers;
    use CreatesSpecialLeaveTypes;
    use GrantsApprovalPermission;
    use RefreshDatabase;

    private function monthReady(User $employee): string
    {
        $this->actingAs($employee)->postJson('/api/attendance/clock-in')->assertSuccessful();
        $this->actingAs($employee)->postJson('/api/attendance/clock-out')->assertSuccessful();

        return Carbon::today($employee->timezone)->format('Y-m');
    }

    private function claimReady(User $employee, int $amount = 50000, ?int $threshold = null): string
    {
        $category = ExpenseCategory::query()->create([
            'code' => 'transportation', 'name' => '交通費',
            'evidence_type_default' => ExpenseCategory::EVIDENCE_FACT_REFERENCE_AVAILABLE,
            'approval_skip_threshold' => $threshold,
        ]);
        $claimId = $this->actingAs($employee)->postJson('/api/expense-claims')->json('id');
        $this->actingAs($employee)->postJson("/api/expense-claims/{$claimId}/items", [
            'category_id' => $category->id, 'amount' => $amount,
        ])->assertCreated();

        return $claimId;
    }

    /** @return array<string, mixed> */
    private function lastEvent(string $eventClass, string $aggregateUuid): array
    {
        return EloquentStoredEvent::query()->where('event_class', $eventClass)->where('aggregate_uuid', $aggregateUuid)
            ->orderByDesc('id')->firstOrFail()->event_properties;
    }

    private function workflowOf(string $subjectType, string $subjectId): WorkflowRequest
    {
        return WorkflowRequest::query()->where('subject_type', $subjectType)->where('subject_id', $subjectId)->firstOrFail();
    }

    /** @return array<string, array{0: bool}> */
    public static function withoutPermission(): array
    {
        return ['権限あり' => [false], '権限なしの一般社員' => [true]];
    }

    // --- 承認要設定 -------------------------------------------------------

    public function test_attendance_month_requiring_approval_without_approver_is_unprocessable_and_leaves_nothing(): void
    {
        SystemSetting::current()->update(['attendance_requires_approval' => true]);
        $employee = User::factory()->create();
        $yearMonth = $this->monthReady($employee);

        $this->postJson("/api/attendance/months/{$yearMonth}/submit", [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['approver_user_id'])
            ->assertJsonPath('errors.approver_user_id.0', '承認者を指定してください。');

        $this->assertSame(0, AttendanceMonth::query()->count());
        $this->assertSame(0, WorkflowRequest::query()->count(), '下書きごと巻き戻る');
    }

    public function test_expense_claim_requiring_approval_without_approver_is_unprocessable_and_leaves_nothing(): void
    {
        SystemSetting::current()->update(['expense_claim_requires_approval' => true]);
        $employee = User::factory()->create();
        $claimId = $this->claimReady($employee);

        $this->postJson("/api/expense-claims/{$claimId}/submit", [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['approver_user_id'])
            ->assertJsonPath('errors.approver_user_id.0', '承認者を指定してください。');

        $this->assertSame('draft', ExpenseClaim::query()->findOrFail($claimId)->status);
        $this->assertSame(0, WorkflowRequest::query()->count());
    }

    public function test_attendance_month_requiring_approval_with_approver_is_pending(): void
    {
        SystemSetting::current()->update(['attendance_requires_approval' => true]);
        $employee = User::factory()->create();
        $approver = User::factory()->create();
        $yearMonth = $this->monthReady($employee);

        $this->postJson("/api/attendance/months/{$yearMonth}/submit", ['approver_user_id' => $approver->id])
            ->assertSuccessful()->assertJsonPath('status', 'submitted');

        $month = AttendanceMonth::query()->firstOrFail();
        $this->assertSame($approver->id, $month->approver_user_id);
        $workflow = $this->workflowOf('attendance_month', $month->id);
        $this->assertSame('submitted', $workflow->status);
        $this->assertSame($approver->id, $workflow->approver_user_id);
        $this->assertSame(1, EntityShare::query()->where('shared_with_user_id', $approver->id)->count());
    }

    public function test_expense_claim_requiring_approval_with_approver_is_pending(): void
    {
        SystemSetting::current()->update(['expense_claim_requires_approval' => true]);
        $employee = User::factory()->create();
        $approver = User::factory()->create();
        $claimId = $this->claimReady($employee);

        $this->postJson("/api/expense-claims/{$claimId}/submit", ['approver_user_id' => $approver->id])
            ->assertOk()->assertJsonPath('status', 'in_review');

        $this->assertSame($approver->id, ExpenseClaim::query()->findOrFail($claimId)->approver_user_id);
        $workflow = $this->workflowOf('expense_claim', $claimId);
        $this->assertSame('submitted', $workflow->status);
        $this->assertSame($approver->id, $workflow->approver_user_id);
    }

    // --- 承認不要設定 -----------------------------------------------------

    #[DataProvider('withoutPermission')]
    public function test_attendance_month_not_requiring_approval_without_approver_is_approved_with_null_approver(bool $revoke): void
    {
        SystemSetting::current()->update(['attendance_requires_approval' => false]);
        $employee = User::factory()->create();
        $yearMonth = $this->monthReady($employee);
        if ($revoke) {
            $this->revokeApprovalBaseline($employee);
        }

        $this->postJson("/api/attendance/months/{$yearMonth}/submit", [])
            ->assertSuccessful()->assertJsonPath('status', 'approved');

        $month = AttendanceMonth::query()->firstOrFail();
        $this->assertNull($month->approver_user_id);
        $workflow = $this->workflowOf('attendance_month', $month->id);
        $this->assertSame('approved', $workflow->status);
        $this->assertNull($workflow->approver_user_id);
        $this->assertNull($this->lastEvent('attendance_month.approved', $month->id)['approvedByUserId']);
        $this->assertNull($this->lastEvent('attendance_month.submitted', $month->id)['approverUserId']);
        $this->assertNull($this->lastEvent('workflow_request.approved', $workflow->id)['approvedByUserId']);
        $this->assertNull($this->lastEvent('workflow_request.submitted', $workflow->id)['approverUserId']);
        $this->assertSame(0, EntityShare::query()->count(), '承認者が無いので共有の記録は作らない');
    }

    #[DataProvider('withoutPermission')]
    public function test_expense_claim_not_requiring_approval_without_approver_is_approved_with_null_approver(bool $revoke): void
    {
        SystemSetting::current()->update(['expense_claim_requires_approval' => false]);
        $employee = User::factory()->create();
        $claimId = $this->claimReady($employee);
        if ($revoke) {
            $this->revokeApprovalBaseline($employee);
        }

        $this->postJson("/api/expense-claims/{$claimId}/submit")
            ->assertOk()->assertJsonPath('status', 'approved');

        $this->assertNull(ExpenseClaim::query()->findOrFail($claimId)->approver_user_id);
        $workflow = $this->workflowOf('expense_claim', $claimId);
        $this->assertSame('approved', $workflow->status);
        $this->assertNull($workflow->approver_user_id);
        $this->assertNull($this->lastEvent('expense_claim.approved', $claimId)['approvedByUserId']);
        $this->assertNull($this->lastEvent('expense_claim.submitted', $claimId)['approverUserId']);
        $this->assertNull($this->lastEvent('workflow_request.approved', $workflow->id)['approvedByUserId']);
        $this->assertSame(0, EntityShare::query()->count());
    }

    #[DataProvider('withoutPermission')]
    public function test_attendance_month_not_requiring_approval_ignores_a_given_approver(bool $revoke): void
    {
        SystemSetting::current()->update(['attendance_requires_approval' => false]);
        $employee = User::factory()->create();
        $approver = User::factory()->create();
        $yearMonth = $this->monthReady($employee);
        if ($revoke) {
            $this->revokeApprovalBaseline($employee);
        }

        $this->postJson("/api/attendance/months/{$yearMonth}/submit", ['approver_user_id' => $approver->id])
            ->assertSuccessful()->assertJsonPath('status', 'approved');

        $month = AttendanceMonth::query()->firstOrFail();
        $this->assertNull($month->approver_user_id);
        $workflow = $this->workflowOf('attendance_month', $month->id);
        $this->assertSame('approved', $workflow->status);
        $this->assertNull($workflow->approver_user_id);
        $this->assertNull($this->lastEvent('workflow_request.approved', $workflow->id)['approvedByUserId']);
        $this->assertSame(0, EntityShare::query()->count());
    }

    #[DataProvider('withoutPermission')]
    public function test_expense_claim_not_requiring_approval_ignores_a_given_approver(bool $revoke): void
    {
        SystemSetting::current()->update(['expense_claim_requires_approval' => false]);
        $employee = User::factory()->create();
        $approver = User::factory()->create();
        $claimId = $this->claimReady($employee);
        if ($revoke) {
            $this->revokeApprovalBaseline($employee);
        }

        $this->postJson("/api/expense-claims/{$claimId}/submit", ['approver_user_id' => $approver->id])
            ->assertOk()->assertJsonPath('status', 'approved');

        $this->assertNull(ExpenseClaim::query()->findOrFail($claimId)->approver_user_id);
        $workflow = $this->workflowOf('expense_claim', $claimId);
        $this->assertSame('approved', $workflow->status);
        $this->assertNull($workflow->approver_user_id);
        $this->assertSame(0, EntityShare::query()->count());
    }

    #[DataProvider('withoutPermission')]
    public function test_expense_claim_under_threshold_with_approval_required_is_approved_without_approver(bool $revoke): void
    {
        SystemSetting::current()->update(['expense_claim_requires_approval' => true]);
        $employee = User::factory()->create();
        $claimId = $this->claimReady($employee, amount: 5000, threshold: 10000);
        if ($revoke) {
            $this->revokeApprovalBaseline($employee);
        }

        $this->postJson("/api/expense-claims/{$claimId}/submit", [])
            ->assertOk()->assertJsonPath('status', 'approved');

        $this->assertNull(ExpenseClaim::query()->findOrFail($claimId)->approver_user_id);
        $workflow = $this->workflowOf('expense_claim', $claimId);
        $this->assertSame('approved', $workflow->status);
        $this->assertNull($this->lastEvent('workflow_request.approved', $workflow->id)['approvedByUserId']);
    }

    // --- 自己承認(承認要設定。A2の回帰) ----------------------------------

    public function test_self_approval_without_permission_is_still_rejected_for_both(): void
    {
        SystemSetting::current()->update(['attendance_requires_approval' => true, 'expense_claim_requires_approval' => true]);
        $employee = User::factory()->create();
        $yearMonth = $this->monthReady($employee);
        $claimId = $this->claimReady($employee);
        $this->revokeApprovalBaseline($employee);

        $this->postJson("/api/attendance/months/{$yearMonth}/submit", ['approver_user_id' => $employee->id])
            ->assertUnprocessable()->assertJsonValidationErrors(['approver_user_id']);
        $this->postJson("/api/expense-claims/{$claimId}/submit", ['approver_user_id' => $employee->id])
            ->assertUnprocessable()->assertJsonValidationErrors(['approver_user_id']);
        $this->assertSame(0, AttendanceMonth::query()->count());
    }

    // --- 月次の承認前ガードの失敗は下書きごと巻き戻る -----------------------

    public function test_leave_approval_guard_failure_rolls_back_the_draft_workflow_request(): void
    {
        $employee = User::factory()->create();
        $approver = User::factory()->create();
        $workStyle = $this->makeCompensatoryWorkStyle();
        $this->makeCompensatoryWorkingDayShift($employee, $workStyle, '2026-08-10');
        $type = $this->createSpecialLeaveType(['name' => '誕生日休暇', 'is_active' => true, 'requires_grant' => false]);
        $this->actingAs($employee)->postJson('/api/special-leave/requests/workflow', [
            'special_leave_type_id' => $type->id, 'target_date' => '2026-08-10', 'leave_type' => 'full', 'approver_user_id' => $approver->id,
        ])->assertCreated();
        $workflowCountBefore = WorkflowRequest::query()->count();

        $this->actingAs($employee)->postJson('/api/attendance/months/2026-08/submit', ['approver_user_id' => $approver->id])
            ->assertUnprocessable();

        $this->assertSame(0, AttendanceMonth::query()->count());
        $this->assertSame($workflowCountBefore, WorkflowRequest::query()->count(), '月次の下書きは残らない');
    }

    // --- 承認者nullのイベントの再生 -----------------------------------------

    public function test_events_with_a_null_approver_project_without_error_and_old_events_still_read(): void
    {
        SystemSetting::current()->update(['attendance_requires_approval' => false, 'expense_claim_requires_approval' => false]);
        $employee = User::factory()->create();
        $yearMonth = $this->monthReady($employee);
        $claimId = $this->claimReady($employee);
        $this->postJson("/api/attendance/months/{$yearMonth}/submit", [])->assertSuccessful();
        $this->postJson("/api/expense-claims/{$claimId}/submit")->assertOk();
        $month = AttendanceMonth::query()->firstOrFail();
        $workflowId = $this->workflowOf('expense_claim', $claimId)->id;

        $stored = fn (string $class, string $uuid) => EloquentStoredEvent::query()->where('event_class', $class)->where('aggregate_uuid', $uuid)->firstOrFail()->event;

        $monthSubmitted = $stored('attendance_month.submitted', $month->id);
        $claimSubmitted = $stored('expense_claim.submitted', $claimId);
        $workflowSubmitted = $stored('workflow_request.submitted', $workflowId);
        $this->assertInstanceOf(AttendanceMonthSubmitted::class, $monthSubmitted);
        $this->assertInstanceOf(ExpenseClaimSubmitted::class, $claimSubmitted);
        $this->assertInstanceOf(WorkflowRequestSubmitted::class, $workflowSubmitted);
        $this->assertNull($monthSubmitted->approverUserId);

        app(AttendanceMonthProjector::class)->onAttendanceMonthSubmitted($monthSubmitted);
        app(ExpenseClaimProjector::class)->onExpenseClaimSubmitted($claimSubmitted);
        app(WorkflowRequestProjector::class)->onWorkflowRequestSubmitted($workflowSubmitted);
        app(AttendanceMonthProjector::class)->onAttendanceMonthShared($stored('attendance_month.shared', $month->id));
        app(ExpenseClaimProjector::class)->onExpenseClaimShared($stored('expense_claim.shared', $claimId));
        $this->assertInstanceOf(AttendanceMonthShared::class, $stored('attendance_month.shared', $month->id));
        $this->assertInstanceOf(ExpenseClaimShared::class, $stored('expense_claim.shared', $claimId));
        $this->assertSame(0, EntityShare::query()->count());

        // 旧イベント(承認者あり。sharedWithUserIdとapproverUserIdを持つ形)は従来どおり読める。
        $approver = User::factory()->create();
        $this->assertSame($approver->id, (new WorkflowRequestSubmitted(submittedByUserId: $workflowSubmitted->submittedByUserId, approverUserId: $approver->id))->approverUserId);
    }
}
