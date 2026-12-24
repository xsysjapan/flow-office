<?php

namespace Tests\Feature\Workflow;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\PaidLeaveAccount\Commands\GrantPaidLeave;
use App\Domain\PaidLeaveRequest\Reactors\PaidLeaveRequestOnWorkflowRequestReactor;
use App\Domain\SpecialLeave\Reactors\SpecialLeaveRequestOnWorkflowRequestReactor;
use App\Domain\CompensatoryLeave\Reactors\CompensatoryLeaveRequestOnWorkflowRequestReactor;
use App\Domain\Workflow\Events\WorkflowRequestRejected;
use App\Models\PaidLeaveRequest;
use App\Models\RequestType;
use App\Models\User;
use App\Models\WorkflowRequest;
use App\Models\WorkflowRequestStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\CompensatoryLeave\CompensatoryLeaveTestHelpers;
use Tests\Support\CreatesRequestTypes;
use Tests\Support\GrantsApprovalPermission;
use Tests\TestCase;

/**
 * 却下(最終状態)と「申請し直す」の確認(changeset 20261224-rejection-final-state)。
 * 却下された申請は最終で、同じIDでは提出・取消できない。再申請は新しい申請IDで作り、前の申請IDを保持する。
 * 承認者本人・提出済みのみ却下できる。連携(限定トークン)からは承認の権限(approvals:self:decide)で却下できる。
 * 業務側の連鎖(休暇の消化の取消など)は WorkflowRequestRejectionBusinessTest で確かめる。
 */
class WorkflowRequestRejectionResubmissionTest extends TestCase
{
    use CompensatoryLeaveTestHelpers;
    use CreatesRequestTypes;
    use GrantsApprovalPermission;
    use RefreshDatabase;

    private User $applicant;

    private User $approver;

    private RequestType $requestType;

    protected function setUp(): void
    {
        parent::setUp();

        $this->applicant = User::factory()->create();
        $this->approver = $this->createApprover();
        $this->requestType = $this->createRequestType([
            'code' => 'general_request',
            'name' => '一般申請',
            'form_schema' => [],
            'requires_backoffice_task' => false,
            'is_active' => true,
        ]);
    }

    /** 汎用の申請を提出し、承認者が却下した申請のIDを返す。 */
    private function rejectedRequest(): string
    {
        $id = $this->submittedRequest();
        $this->actingAs($this->approver)->postJson("/api/workflow-requests/{$id}/reject", ['reason' => '要件を満たしていません'])
            ->assertOk()->assertJsonPath('status', 'rejected');

        return $id;
    }

    private function submittedRequest(): string
    {
        $id = $this->actingAs($this->applicant)->postJson('/api/workflow-requests', [
            'request_type_code' => $this->requestType->code,
            'title' => '却下される申請',
            'form_data' => ['amount' => 1200],
            'approver_user_id' => $this->approver->id,
        ])->assertCreated()->json('id');
        $this->actingAs($this->applicant)->postJson("/api/workflow-requests/{$id}/submit")->assertOk();

        return $id;
    }

    public function test_a_rejected_request_is_resubmitted_as_a_new_request_and_keeps_the_previous_id(): void
    {
        $rejectedId = $this->rejectedRequest();

        $response = $this->actingAs($this->applicant)->postJson("/api/workflow-requests/{$rejectedId}/resubmit-draft")
            ->assertCreated()
            ->assertJsonPath('status', 'draft')
            ->assertJsonPath('resubmission_of', $rejectedId)
            ->assertJsonPath('is_resubmission_of_rejected', true)
            ->assertJsonPath('resubmission_rejected.reason', '要件を満たしていません')
            ->assertJsonPath('resubmission_rejected.rejected_by.id', $this->approver->id)
            ->assertJsonPath('resubmission_returned', null);
        $newId = $response->json('id');

        $this->assertNotSame($rejectedId, $newId);
        // 元の申請は却下のまま(最終。取消・提出はできない)。
        $this->assertSame(WorkflowRequestStatus::REJECTED, WorkflowRequest::query()->findOrFail($rejectedId)->status);

        // 新しい申請は提出して承認まで進められる。
        $this->actingAs($this->applicant)->postJson("/api/workflow-requests/{$newId}/submit", ['approver_user_id' => $this->approver->id])
            ->assertOk()->assertJsonPath('status', 'submitted');
        $this->actingAs($this->approver)->postJson("/api/workflow-requests/{$newId}/approve")->assertOk()->assertJsonPath('status', 'approved');
        $this->assertSame(WorkflowRequestStatus::REJECTED, WorkflowRequest::query()->findOrFail($rejectedId)->status);
    }

    public function test_store_with_resubmission_of_a_rejected_request_creates_a_new_request(): void
    {
        $rejectedId = $this->rejectedRequest();

        $newId = $this->actingAs($this->applicant)->postJson('/api/workflow-requests', [
            'request_type_code' => $this->requestType->code, 'title' => '再申請', 'form_data' => ['amount' => 1200],
            'approver_user_id' => $this->approver->id, 'resubmission_of' => $rejectedId,
        ])->assertCreated()->assertJsonPath('resubmission_of', $rejectedId)->json('id');

        $this->assertNotSame($rejectedId, $newId);
        $this->assertSame(2, WorkflowRequest::query()->count());
    }

    public function test_the_resource_of_a_returned_origin_keeps_the_returned_fields_and_is_not_marked_as_rejected(): void
    {
        $id = $this->submittedRequest();
        $this->actingAs($this->approver)->postJson("/api/workflow-requests/{$id}/return", ['comment' => '金額を確認してください'])->assertOk();

        $newId = $this->actingAs($this->applicant)->postJson("/api/workflow-requests/{$id}/resubmit-draft")->assertCreated()->json('id');

        $this->actingAs($this->applicant)->getJson("/api/workflow-requests/{$newId}")
            ->assertOk()
            ->assertJsonPath('is_resubmission_of_rejected', false)
            ->assertJsonPath('resubmission_rejected', null)
            ->assertJsonPath('resubmission_returned.comment', '金額を確認してください');
    }

    public function test_a_rejected_request_cannot_be_submitted_cancelled_returned_or_rejected_again(): void
    {
        $id = $this->rejectedRequest();

        $this->actingAs($this->applicant)->postJson("/api/workflow-requests/{$id}/submit")->assertStatus(422);
        $this->actingAs($this->applicant)->postJson("/api/workflow-requests/{$id}/cancel", ['reason' => 'やめる'])->assertStatus(422);
        $this->actingAs($this->approver)->postJson("/api/workflow-requests/{$id}/return", ['comment' => '差戻し'])->assertStatus(422);
        $this->actingAs($this->approver)->postJson("/api/workflow-requests/{$id}/reject", ['reason' => '二重'])->assertStatus(422)
            ->assertJsonPath('message', '提出済みの申請のみ却下できます。');

        $this->assertSame(WorkflowRequestStatus::REJECTED, WorkflowRequest::query()->findOrFail($id)->status);
    }

    public function test_only_the_designated_approver_can_reject_and_only_a_submitted_request_can_be_rejected(): void
    {
        $stranger = User::factory()->create();
        $id = $this->submittedRequest();

        $this->actingAs($stranger)->postJson("/api/workflow-requests/{$id}/reject", ['reason' => '理由'])->assertStatus(422)
            ->assertJsonPath('message', '指定された承認者のみ却下できます。');
        $this->assertSame(WorkflowRequestStatus::SUBMITTED, WorkflowRequest::query()->findOrFail($id)->status);

        $draftId = $this->actingAs($this->applicant)->postJson('/api/workflow-requests', [
            'request_type_code' => $this->requestType->code, 'title' => '下書き', 'form_data' => [], 'approver_user_id' => $this->approver->id,
        ])->assertCreated()->json('id');
        $this->actingAs($this->approver)->postJson("/api/workflow-requests/{$draftId}/reject", ['reason' => '理由'])->assertStatus(422)
            ->assertJsonPath('message', '提出済みの申請のみ却下できます。');
    }

    public function test_a_rejected_request_of_a_business_leave_can_be_resubmitted_and_keeps_the_previous_workflow_id(): void
    {
        $employee = User::factory()->create();
        $workStyle = $this->makeCompensatoryWorkStyle();
        foreach (['2026-08-10', '2026-08-11'] as $date) {
            $this->makeCompensatoryWorkingDayShift($employee, $workStyle, $date);
        }
        app(CommandBus::class)->dispatch(new GrantPaidLeave($employee->id, '2025-07-01', '2027-06-30', 10.0, null));

        $leaveId = $this->actingAs($employee)->postJson('/api/paid-leave/requests/workflow', [
            'dates' => ['2026-08-10', '2026-08-11'], 'leave_type' => 'full', 'approver_user_id' => $this->approver->id,
        ])->assertCreated()->json('id');
        $rejectedWorkflowId = (string) WorkflowRequest::query()->where('subject_type', 'paid_leave_request')->where('subject_id', $leaveId)->value('id');
        $this->actingAs($this->approver)->postJson("/api/workflow-requests/{$rejectedWorkflowId}/reject", ['reason' => '日程が重なります'])->assertOk();

        $newLeaveId = $this->actingAs($employee)->postJson('/api/paid-leave/requests/workflow', [
            'dates' => ['2026-08-10'], 'leave_type' => 'full', 'approver_user_id' => $this->approver->id,
            'resubmission_of' => $rejectedWorkflowId,
        ])->assertCreated()->json('id');
        $newWorkflowId = (string) WorkflowRequest::query()->where('subject_type', 'paid_leave_request')->where('subject_id', $newLeaveId)->value('id');

        $this->assertNotSame($leaveId, $newLeaveId);
        $this->assertSame($rejectedWorkflowId, WorkflowRequest::query()->findOrFail($newWorkflowId)->resubmission_of);
        $this->actingAs($this->approver)->getJson("/api/workflow-requests/{$newWorkflowId}")->assertOk()
            ->assertJsonPath('resubmission_of', $rejectedWorkflowId)
            ->assertJsonPath('is_resubmission_of_rejected', true)
            ->assertJsonPath('resubmission_rejected.reason', '日程が重なります');
        $this->assertSame('returned', PaidLeaveRequest::query()->findOrFail($leaveId)->status);
        $this->assertSame('rejected', WorkflowRequest::query()->findOrFail($rejectedWorkflowId)->status);
    }

    public function test_a_limited_token_with_the_decide_ability_can_reject_a_business_request_and_one_without_it_cannot(): void
    {
        $employee = User::factory()->create();
        $workStyle = $this->makeCompensatoryWorkStyle();
        $this->makeCompensatoryWorkingDayShift($employee, $workStyle, '2026-08-10');
        app(CommandBus::class)->dispatch(new GrantPaidLeave($employee->id, '2025-07-01', '2027-06-30', 10.0, null));
        $leaveId = $this->actingAs($employee)->postJson('/api/paid-leave/requests/workflow', [
            'dates' => ['2026-08-10'], 'leave_type' => 'full', 'approver_user_id' => $this->approver->id,
        ])->assertCreated()->json('id');
        $workflowId = (string) WorkflowRequest::query()->where('subject_type', 'paid_leave_request')->where('subject_id', $leaveId)->value('id');
        $this->app['auth']->forgetGuards();

        $readOnly = $this->approver->createToken('read', ['approvals:self:read'])->plainTextToken;
        $this->withToken($readOnly)->postJson("/api/workflow-requests/{$workflowId}/reject", ['reason' => '理由'])->assertForbidden();
        $this->app['auth']->forgetGuards();

        $decide = $this->approver->createToken('decide', ['approvals:self:read', 'approvals:self:decide'])->plainTextToken;
        $this->withToken($decide)->postJson("/api/workflow-requests/{$workflowId}/reject", ['reason' => '連携から却下'])
            ->assertOk()->assertJsonPath('status', 'rejected');

        $this->assertSame('returned', PaidLeaveRequest::query()->findOrFail($leaveId)->status);
    }

    public function test_the_reactors_of_a_rejection_are_idempotent_when_the_event_is_handled_again(): void
    {
        $employee = User::factory()->create();
        $workStyle = $this->makeCompensatoryWorkStyle();
        $this->makeCompensatoryWorkingDayShift($employee, $workStyle, '2026-08-10');
        app(CommandBus::class)->dispatch(new GrantPaidLeave($employee->id, '2025-07-01', '2027-06-30', 10.0, null));
        $leaveId = $this->actingAs($employee)->postJson('/api/paid-leave/requests/workflow', [
            'dates' => ['2026-08-10'], 'leave_type' => 'full', 'approver_user_id' => $this->approver->id,
        ])->assertCreated()->json('id');
        $workflowId = (string) WorkflowRequest::query()->where('subject_type', 'paid_leave_request')->where('subject_id', $leaveId)->value('id');
        $this->actingAs($this->approver)->postJson("/api/workflow-requests/{$workflowId}/reject", ['reason' => '却下'])->assertOk();

        $event = (new WorkflowRequestRejected(rejectedByUserId: $this->approver->id, reason: '却下'))->setAggregateRootUuid($workflowId);
        app(PaidLeaveRequestOnWorkflowRequestReactor::class)->onWorkflowRequestRejected($event);
        app(PaidLeaveRequestOnWorkflowRequestReactor::class)->onWorkflowRequestRejected($event);

        // 差戻しの記録は1回だけ(二重に処理しても増えない)。
        $this->assertSame(1, DB::table('stored_events')->where('aggregate_uuid', $leaveId)->where('event_class', 'paid_leave_request.returned')->count());
        $this->assertSame('returned', PaidLeaveRequest::query()->findOrFail($leaveId)->status);
    }

    public function test_the_special_and_compensatory_reactors_do_nothing_for_an_unlinked_workflow_on_rejection(): void
    {
        $unknown = (string) \Illuminate\Support\Str::uuid();
        $event = (new WorkflowRequestRejected(rejectedByUserId: $this->approver->id, reason: '却下'))->setAggregateRootUuid($unknown);

        app(SpecialLeaveRequestOnWorkflowRequestReactor::class)->onWorkflowRequestRejected($event);
        app(CompensatoryLeaveRequestOnWorkflowRequestReactor::class)->onWorkflowRequestRejected($event);

        $this->assertSame(0, DB::table('stored_events')->whereIn('event_class', ['special_leave.request_returned', 'compensatory_leave.request_returned'])->count());
    }
}
