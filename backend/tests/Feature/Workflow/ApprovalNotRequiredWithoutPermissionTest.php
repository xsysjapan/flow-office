<?php

namespace Tests\Feature\Workflow;

use App\Domain\Attendance\Events\AttendanceMonthShared;
use App\Domain\Attendance\Projectors\AttendanceMonthProjector;
use App\Domain\EventSourcing\CommandBus;
use App\Domain\ExpenseClaim\Events\ExpenseClaimShared;
use App\Domain\ExpenseClaim\Projectors\ExpenseClaimProjector;
use App\Domain\Workflow\Commands\DraftWorkflowRequest;
use App\Domain\Workflow\Commands\SubmitWorkflowRequest;
use App\Models\AttendanceMonth;
use App\Models\ExpenseCategory;
use App\Models\ExpenseClaim;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\WorkflowRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Spatie\EventSourcing\StoredEvents\Models\EloquentStoredEvent;
use Tests\Support\CreatesRequestTypes;
use Tests\Support\GrantsApprovalPermission;
use Tests\TestCase;

/**
 * 承認不要設定(attendance_requires_approval=false / expense_claim_requires_approval=false)のとき、
 * approval.execute を持たない一般社員が月次勤怠・経費精算を提出できること。
 *
 * 懸念: 承認者省略時は申請者本人をプレースホルダの承認者にして SubmitWorkflowRequest を発行するため、
 * SubmitWorkflowRequestHandler の自己承認チェック(approval.execute 必須)で422になり提出が巻き戻るのでは
 * ないか、を確かめる。
 */
class ApprovalNotRequiredWithoutPermissionTest extends TestCase
{
    use CreatesRequestTypes;
    use GrantsApprovalPermission;
    use RefreshDatabase;

    public function test_attendance_month_without_approver_and_without_approval_permission_is_submitted_and_approved(): void
    {
        SystemSetting::current()->update(['attendance_requires_approval' => false]);

        $employee = User::factory()->create();
        $yearMonth = Carbon::today($employee->timezone)->format('Y-m');

        $this->actingAs($employee)->postJson('/api/attendance/clock-in')->assertSuccessful();
        $this->actingAs($employee)->postJson('/api/attendance/clock-out')->assertSuccessful();
        $this->revokeApprovalBaseline($employee);

        $this->postJson("/api/attendance/months/{$yearMonth}/submit", [])
            ->assertSuccessful()
            ->assertJsonPath('status', 'approved');

        $month = AttendanceMonth::query()->where('user_id', $employee->id)->where('year_month', $yearMonth)->firstOrFail();
        $this->assertSame('approved', $month->status);

        $workflowRequest = WorkflowRequest::query()->where('subject_type', 'attendance_month')->where('subject_id', $month->id)->first();
        $this->assertNotNull($workflowRequest);
        $this->assertSame('approved', $workflowRequest->status);
    }

    public function test_expense_claim_without_approver_and_without_approval_permission_is_submitted_and_approved(): void
    {
        SystemSetting::current()->update(['expense_claim_requires_approval' => false]);

        $employee = User::factory()->create();
        $category = $this->makeCategory();

        $claimId = $this->actingAs($employee)->postJson('/api/expense-claims')->json('id');
        $this->actingAs($employee)->postJson("/api/expense-claims/{$claimId}/items", [
            'category_id' => $category->id, 'amount' => 50000,
        ])->assertCreated();
        $this->revokeApprovalBaseline($employee);

        $this->postJson("/api/expense-claims/{$claimId}/submit")
            ->assertOk()
            ->assertJsonPath('status', 'approved');

        $workflowRequest = WorkflowRequest::query()
            ->where('subject_type', 'expense_claim')
            ->where('subject_id', $claimId)
            ->firstOrFail();
        $this->assertSame('approved', $workflowRequest->status);
    }

    public function test_control_attendance_month_without_approver_is_approved_when_employee_has_approval_permission(): void
    {
        SystemSetting::current()->update(['attendance_requires_approval' => false]);

        $employee = User::factory()->create();
        $yearMonth = Carbon::today($employee->timezone)->format('Y-m');

        $this->actingAs($employee)->postJson('/api/attendance/clock-in')->assertSuccessful();
        $this->actingAs($employee)->postJson('/api/attendance/clock-out')->assertSuccessful();

        $this->actingAs($employee)
            ->postJson("/api/attendance/months/{$yearMonth}/submit", [])
            ->assertSuccessful()
            ->assertJsonPath('status', 'approved');
    }

    public function test_control_expense_claim_without_approver_is_approved_when_employee_has_approval_permission(): void
    {
        SystemSetting::current()->update(['expense_claim_requires_approval' => false]);

        $employee = User::factory()->create();
        $category = $this->makeCategory();

        $claimId = $this->actingAs($employee)->postJson('/api/expense-claims')->json('id');
        $this->actingAs($employee)->postJson("/api/expense-claims/{$claimId}/items", [
            'category_id' => $category->id, 'amount' => 50000,
        ])->assertCreated();

        $this->actingAs($employee)
            ->postJson("/api/expense-claims/{$claimId}/submit")
            ->assertOk()
            ->assertJsonPath('status', 'approved');
    }

    public function test_attendance_month_with_approval_required_and_self_as_approver_is_rejected_without_permission(): void
    {
        SystemSetting::current()->update(['attendance_requires_approval' => true]);

        $employee = User::factory()->create();
        $yearMonth = Carbon::today($employee->timezone)->format('Y-m');

        $this->actingAs($employee)->postJson('/api/attendance/clock-in')->assertSuccessful();
        $this->actingAs($employee)->postJson('/api/attendance/clock-out')->assertSuccessful();
        $this->revokeApprovalBaseline($employee);

        $this->postJson("/api/attendance/months/{$yearMonth}/submit", ['approver_user_id' => $employee->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['approver_user_id']);
    }

    public function test_expense_claim_with_approval_required_and_self_as_approver_is_rejected_without_permission(): void
    {
        SystemSetting::current()->update(['expense_claim_requires_approval' => true]);

        $employee = User::factory()->create();
        $category = $this->makeCategory();

        $claimId = $this->actingAs($employee)->postJson('/api/expense-claims')->json('id');
        $this->actingAs($employee)->postJson("/api/expense-claims/{$claimId}/items", [
            'category_id' => $category->id, 'amount' => 50000,
        ])->assertCreated();
        $this->revokeApprovalBaseline($employee);

        $this->postJson("/api/expense-claims/{$claimId}/submit", ['approver_user_id' => $employee->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['approver_user_id']);
    }

    public function test_expense_claim_under_threshold_with_approval_required_is_approved_without_permission(): void
    {
        SystemSetting::current()->update(['expense_claim_requires_approval' => true]);

        $employee = User::factory()->create();
        $category = $this->makeCategory(approvalSkipThreshold: 10000);

        $claimId = $this->actingAs($employee)->postJson('/api/expense-claims')->json('id');
        $this->actingAs($employee)->postJson("/api/expense-claims/{$claimId}/items", [
            'category_id' => $category->id, 'amount' => 5000,
        ])->assertCreated();
        $this->revokeApprovalBaseline($employee);

        $this->postJson("/api/expense-claims/{$claimId}/submit", ['approver_user_id' => $employee->id])
            ->assertOk()
            ->assertJsonPath('status', 'approved');

        $workflowRequest = WorkflowRequest::query()
            ->where('subject_type', 'expense_claim')
            ->where('subject_id', $claimId)
            ->firstOrFail();
        $this->assertSame('approved', $workflowRequest->status);
    }

    public function test_a_submit_recorded_without_the_auto_approved_flag_still_reconstructs_and_projects(): void
    {
        SystemSetting::current()->update(['attendance_requires_approval' => false, 'expense_claim_requires_approval' => false]);

        $employee = User::factory()->create();
        $yearMonth = Carbon::today($employee->timezone)->format('Y-m');
        $category = $this->makeCategory();

        $this->actingAs($employee)->postJson('/api/attendance/clock-in')->assertSuccessful();
        $this->actingAs($employee)->postJson('/api/attendance/clock-out')->assertSuccessful();
        $this->actingAs($employee)->postJson("/api/attendance/months/{$yearMonth}/submit", [])->assertSuccessful();
        $month = AttendanceMonth::query()->where('user_id', $employee->id)->where('year_month', $yearMonth)->firstOrFail();

        $claimId = $this->actingAs($employee)->postJson('/api/expense-claims')->json('id');
        $this->actingAs($employee)->postJson("/api/expense-claims/{$claimId}/items", [
            'category_id' => $category->id, 'amount' => 50000,
        ])->assertCreated();
        $this->actingAs($employee)->postJson("/api/expense-claims/{$claimId}/submit")->assertOk();

        // 過去のイベント(autoApproved が無い形式)に見立てて、項目を取り除く。
        foreach (['attendance_month.shared' => $month->id, 'expense_claim.shared' => $claimId] as $eventClass => $aggregateUuid) {
            $stored = EloquentStoredEvent::query()
                ->where('event_class', $eventClass)
                ->where('aggregate_uuid', $aggregateUuid)
                ->firstOrFail();
            $properties = $stored->event_properties;
            unset($properties['autoApproved']);
            $stored->update(['event_properties' => $properties]);
        }

        $attendanceEvent = EloquentStoredEvent::query()
            ->where('event_class', 'attendance_month.shared')->where('aggregate_uuid', $month->id)->firstOrFail()->event;
        $claimEvent = EloquentStoredEvent::query()
            ->where('event_class', 'expense_claim.shared')->where('aggregate_uuid', $claimId)->firstOrFail()->event;

        $this->assertInstanceOf(AttendanceMonthShared::class, $attendanceEvent);
        $this->assertFalse($attendanceEvent->autoApproved);
        $this->assertInstanceOf(ExpenseClaimShared::class, $claimEvent);
        $this->assertFalse($claimEvent->autoApproved);

        // 過去形式のイベントを投影し直しても例外にならず、状態は変わらない。
        app(AttendanceMonthProjector::class)->onAttendanceMonthShared($attendanceEvent);
        app(ExpenseClaimProjector::class)->onExpenseClaimShared($claimEvent);

        $this->assertSame('approved', $month->fresh()->status);
        $this->assertSame('approved', ExpenseClaim::query()->findOrFail($claimId)->status);
    }

    public function test_a_direct_self_submit_with_the_auto_approval_flag_still_requires_permission(): void
    {
        $this->createRequestTypeIfMissing(['code' => 'general_request'] + [
            'name' => '一般申請', 'form_schema' => [], 'requires_backoffice_task' => false, 'is_active' => true,
        ]);
        $applicant = User::factory()->create();
        $id = app(CommandBus::class)->dispatch(new DraftWorkflowRequest(
            requestTypeCode: 'general_request', applicantUserId: $applicant->id, title: '申請', formData: [],
            approverUserId: $applicant->id,
        ))->id;
        $this->revokeApprovalBaseline($applicant);

        // viaReactor=falseの直接提出は、autoApprovalを指定しても承認権限の判定を省かない。
        $this->expectException(ValidationException::class);
        app(CommandBus::class)->dispatch(new SubmitWorkflowRequest(
            workflowRequestId: $id,
            submittedByUserId: $applicant->id,
            approverUserId: $applicant->id,
            viaReactor: false,
            autoApproval: true,
        ));
    }

    private function makeCategory(?int $approvalSkipThreshold = null): ExpenseCategory
    {
        return ExpenseCategory::query()->create([
            'code' => 'transportation', 'name' => '交通費',
            'evidence_type_default' => ExpenseCategory::EVIDENCE_FACT_REFERENCE_AVAILABLE,
            'approval_skip_threshold' => $approvalSkipThreshold,
        ]);
    }
}
