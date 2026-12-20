<?php

namespace Tests\Feature\Workflow;

use App\Models\AttendanceMonth;
use App\Models\ExpenseCategory;
use App\Models\ExpenseClaim;
use App\Models\User;
use App\Models\WorkflowRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;
use Tests\Support\GrantsApprovalPermission;

/**
 * 月次勤怠・経費の「申請し直す」: 業務側は差戻しで編集できる状態に戻り、業務の画面から提出し直すと
 * 元への参照付きの新しいワークフローになる。古い差戻し済みのワークフローは取り消せず、月を巻き戻さない
 * (changeset 20261128-returned-is-final)。
 */
class WorkflowRequestResubmissionSubjectsTest extends TestCase
{
    use GrantsApprovalPermission;
    use RefreshDatabase;

    public function test_returned_monthly_attendance_is_resubmitted_as_a_new_workflow_and_the_old_one_cannot_be_cancelled(): void
    {
        $employee = User::factory()->create();
        $approver = $this->createApprover();
        $yearMonth = Carbon::today($employee->timezone)->format('Y-m');

        $this->actingAs($employee)->postJson('/api/attendance/clock-in')->assertSuccessful();
        $this->actingAs($employee)->postJson('/api/attendance/clock-out')->assertSuccessful();

        $monthId = $this->actingAs($employee)->postJson("/api/attendance/months/{$yearMonth}/submit", [
            'approver_user_id' => $approver->id,
        ])->assertSuccessful()->json('id');
        $oldWorkflow = WorkflowRequest::query()->where('subject_id', $monthId)->firstOrFail();

        $this->actingAs($approver)->postJson("/api/workflow-requests/{$oldWorkflow->id}/return", ['comment' => '不備があります'])->assertOk();
        $this->assertSame('returned', AttendanceMonth::query()->findOrFail($monthId)->status);

        // 差戻しのワークフローは提出できない。
        $this->actingAs($employee)->postJson("/api/workflow-requests/{$oldWorkflow->id}/submit")->assertStatus(422);

        // 業務の画面から提出し直す(resubmission_of付き)と、新しいワークフローが申請中になる。
        $this->actingAs($employee)->postJson("/api/attendance/months/{$yearMonth}/submit", [
            'approver_user_id' => $approver->id,
            'resubmission_of' => $oldWorkflow->id,
        ])->assertSuccessful();

        $newWorkflow = WorkflowRequest::query()->where('subject_id', $monthId)->where('id', '!=', $oldWorkflow->id)->firstOrFail();
        $this->assertSame($oldWorkflow->id, $newWorkflow->resubmission_of);
        $this->assertSame('submitted', $newWorkflow->status);
        $this->assertSame('submitted', AttendanceMonth::query()->findOrFail($monthId)->status);
        $this->actingAs($approver)->getJson("/api/workflow-requests/{$newWorkflow->id}")
            ->assertOk()
            ->assertJsonPath('resubmission_returned.comment', '不備があります')
            ->assertJsonPath('resubmission_returned.returned_by.id', $approver->id);

        // 古い差戻し済みのワークフローは取り消せない。新しい申請で提出済みの月は未提出に戻らない。
        $this->actingAs($employee)->postJson("/api/workflow-requests/{$oldWorkflow->id}/cancel", ['reason' => '古い申請'])->assertStatus(422);
        $this->assertSame('submitted', AttendanceMonth::query()->findOrFail($monthId)->status);
        $this->assertSame('submitted', $newWorkflow->refresh()->status);
    }

    public function test_returned_expense_claim_is_editable_and_resubmitted_as_a_new_workflow(): void
    {
        $employee = User::factory()->create();
        $approver = $this->createApprover();
        $category = ExpenseCategory::query()->create([
            'code' => 'transportation', 'name' => '交通費',
            'evidence_type_default' => ExpenseCategory::EVIDENCE_FACT_REFERENCE_AVAILABLE,
        ]);

        $claimId = $this->actingAs($employee)->postJson('/api/expense-claims')->json('id');
        $this->actingAs($employee)->postJson("/api/expense-claims/{$claimId}/items", [
            'category_id' => $category->id, 'description' => '電車', 'amount' => 500, 'usage_date' => '2026-07-01',
        ])->assertCreated();
        $this->actingAs($employee)->postJson("/api/expense-claims/{$claimId}/submit", ['approver_user_id' => $approver->id])->assertOk();
        $oldWorkflow = WorkflowRequest::query()->where('subject_id', $claimId)->firstOrFail();

        $this->actingAs($approver)->postJson("/api/workflow-requests/{$oldWorkflow->id}/return", ['comment' => '金額が不正です'])->assertOk();
        $this->assertSame('returned', ExpenseClaim::query()->findOrFail($claimId)->status);

        // 差戻しのワークフローは提出も取消もできない。業務側は編集できる。
        $this->actingAs($employee)->postJson("/api/workflow-requests/{$oldWorkflow->id}/submit")->assertStatus(422);
        $this->actingAs($employee)->postJson("/api/workflow-requests/{$oldWorkflow->id}/cancel", ['reason' => 'x'])->assertStatus(422);
        $this->actingAs($employee)->postJson("/api/expense-claims/{$claimId}/items", [
            'category_id' => $category->id, 'description' => '修正', 'amount' => 300, 'usage_date' => '2026-07-02',
        ])->assertCreated();

        $this->actingAs($employee)->postJson("/api/expense-claims/{$claimId}/submit", [
            'approver_user_id' => $approver->id,
            'resubmission_of' => $oldWorkflow->id,
        ])->assertOk()->assertJsonPath('status', 'in_review');

        $newWorkflow = WorkflowRequest::query()->where('subject_id', $claimId)->where('id', '!=', $oldWorkflow->id)->firstOrFail();
        $this->assertSame($oldWorkflow->id, $newWorkflow->resubmission_of);
        $this->assertSame('submitted', $newWorkflow->status);
        $this->assertSame('returned', $oldWorkflow->refresh()->status);
        $this->actingAs($approver)->getJson("/api/workflow-requests/{$newWorkflow->id}")
            ->assertOk()->assertJsonPath('resubmission_returned.comment', '金額が不正です');
    }

    public function test_resubmission_of_a_submitted_workflow_is_rejected(): void
    {
        $employee = User::factory()->create();
        $approver = $this->createApprover();
        $yearMonth = Carbon::today($employee->timezone)->format('Y-m');
        $this->actingAs($employee)->postJson('/api/attendance/clock-in')->assertSuccessful();
        $this->actingAs($employee)->postJson('/api/attendance/clock-out')->assertSuccessful();
        $monthId = $this->actingAs($employee)->postJson("/api/attendance/months/{$yearMonth}/submit", ['approver_user_id' => $approver->id])->json('id');
        $submitted = WorkflowRequest::query()->where('subject_id', $monthId)->firstOrFail();

        $this->actingAs($employee)->postJson("/api/attendance/months/{$yearMonth}/submit", [
            'approver_user_id' => $approver->id, 'resubmission_of' => $submitted->id,
        ])->assertStatus(422);
    }
}
