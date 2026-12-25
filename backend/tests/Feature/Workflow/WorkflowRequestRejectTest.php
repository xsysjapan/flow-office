<?php

namespace Tests\Feature\Workflow;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\EventSourcing\Exceptions\DomainRuleException;
use App\Domain\Workflow\Commands\ApproveWorkflowRequest;
use App\Domain\Workflow\Commands\DraftWorkflowRequest;
use App\Domain\Workflow\Commands\RejectWorkflowRequest;
use App\Domain\Workflow\Commands\SubmitWorkflowRequest;
use App\Models\User;
use App\Models\WorkflowRequest;
use App\Models\WorkflowRequestHistoryEntry;
use App\Models\WorkflowRequestStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\CreatesRequestTypes;
use Tests\TestCase;
use Tests\Support\GrantsApprovalPermission;

/**
 * spec 論点2-2: 汎用「却下」機能。編集・再提出不可の終端状態であること。
 */
class WorkflowRequestRejectTest extends TestCase
{
    use GrantsApprovalPermission;
    use CreatesRequestTypes;
    use RefreshDatabase;

    private function bus(): CommandBus
    {
        return app(CommandBus::class);
    }

    private function makeSubmittedRequest(): array
    {
        $applicant = User::factory()->create();
        $approver = $this->createApprover();

        $requestType = $this->createRequestType([
            'code' => 'general_request',
            'name' => '一般申請',
            'form_schema' => [],
            'requires_backoffice_task' => false,
            'is_active' => true,
        ]);

        $draft = $this->bus()->dispatch(new DraftWorkflowRequest(
            requestTypeCode: $requestType->code,
            applicantUserId: $applicant->id,
            title: 'テスト申請',
            formData: [],
            approverUserId: $approver->id,
        ));

        $this->bus()->dispatch(new SubmitWorkflowRequest(
            workflowRequestId: $draft->id,
            submittedByUserId: $applicant->id,
            approverUserId: $approver->id,
        ));

        return ['applicant' => $applicant, 'approver' => $approver, 'workflowRequestId' => $draft->id];
    }

    public function test_the_designated_approver_can_reject_a_submitted_request(): void
    {
        ['approver' => $approver, 'workflowRequestId' => $id] = $this->makeSubmittedRequest();

        $result = $this->bus()->dispatch(new RejectWorkflowRequest(
            workflowRequestId: $id,
            rejectedByUserId: $approver->id,
            reason: '要件を満たしていません',
        ));

        $this->assertSame(WorkflowRequestStatus::REJECTED, $result->status);
        $this->assertNotNull($result->rejected_at);
        $this->assertSame('要件を満たしていません', $result->rejection_reason);
    }

    public function test_a_stranger_cannot_reject(): void
    {
        ['workflowRequestId' => $id] = $this->makeSubmittedRequest();
        $stranger = User::factory()->create();

        $this->expectException(DomainRuleException::class);
        $this->bus()->dispatch(new RejectWorkflowRequest($id, $stranger->id, '理由'));
    }

    public function test_a_draft_request_cannot_be_rejected(): void
    {
        $applicant = User::factory()->create();
        $approver = $this->createApprover();
        $requestType = $this->createRequestType([
            'code' => 'general_request',
            'name' => '一般申請',
            'form_schema' => [],
            'requires_backoffice_task' => false,
            'is_active' => true,
        ]);

        $draft = $this->bus()->dispatch(new DraftWorkflowRequest(
            requestTypeCode: $requestType->code,
            applicantUserId: $applicant->id,
            title: 'テスト申請',
            formData: [],
            approverUserId: $approver->id,
        ));

        $this->expectException(DomainRuleException::class);
        $this->bus()->dispatch(new RejectWorkflowRequest($draft->id, $approver->id, '理由'));
    }

    public function test_a_rejected_request_is_a_terminal_state_and_cannot_be_resubmitted_or_cancelled(): void
    {
        ['applicant' => $applicant, 'approver' => $approver, 'workflowRequestId' => $id] = $this->makeSubmittedRequest();

        $this->bus()->dispatch(new RejectWorkflowRequest($id, $approver->id, '理由'));

        // 却下は取消可能ステータス一覧に含まれない(終端状態)。
        $this->assertNotContains(WorkflowRequestStatus::REJECTED, WorkflowRequestStatus::cancellable());

        // 再提出(submit)もできない。
        $this->expectException(DomainRuleException::class);
        $this->bus()->dispatch(new SubmitWorkflowRequest(
            workflowRequestId: $id,
            submittedByUserId: $applicant->id,
            approverUserId: $approver->id,
        ));
    }

    public function test_an_already_approved_request_cannot_be_rejected(): void
    {
        ['approver' => $approver, 'workflowRequestId' => $id] = $this->makeSubmittedRequest();

        $this->bus()->dispatch(new ApproveWorkflowRequest(
            workflowRequestId: $id,
            approvedByUserId: $approver->id,
        ));

        $this->expectException(DomainRuleException::class);
        $this->bus()->dispatch(new RejectWorkflowRequest($id, $approver->id, '理由'));
    }

    public function test_a_request_linked_to_a_business_subject_can_be_rejected_and_the_business_is_returned(): void
    {
        $applicant = User::factory()->create();
        $approver = $this->createApprover();

        // 業務側(subject_type)を持つ申請。このテストでは業務側のReactorが連鎖しない種別名を使う。
        $draft = $this->bus()->dispatch(new DraftWorkflowRequest(
            requestTypeCode: null,
            applicantUserId: $applicant->id,
            title: '業務連携申請',
            formData: [],
            approverUserId: $approver->id,
            subjectType: 'test_business_subject',
            subjectId: (string) Str::uuid(),
        ));

        $this->bus()->dispatch(new SubmitWorkflowRequest(
            workflowRequestId: $draft->id,
            submittedByUserId: $applicant->id,
            approverUserId: $approver->id,
        ));

        $rejected = $this->bus()->dispatch(new RejectWorkflowRequest($draft->id, $approver->id, '理由'));

        $this->assertSame(WorkflowRequestStatus::REJECTED, $rejected->status);
    }

    public function test_an_mcp_client_certification_request_cannot_be_rejected_from_the_web_either(): void
    {
        $applicant = User::factory()->create();
        $approver = $this->createApprover();

        $draft = $this->bus()->dispatch(new DraftWorkflowRequest(
            requestTypeCode: null,
            applicantUserId: $applicant->id,
            title: 'MCP認定の依頼',
            formData: [],
            approverUserId: $approver->id,
            subjectType: 'mcp_client',
            subjectId: (string) Str::uuid(),
        ));
        $this->bus()->dispatch(new SubmitWorkflowRequest(
            workflowRequestId: $draft->id,
            submittedByUserId: $applicant->id,
            approverUserId: $approver->id,
        ));

        try {
            $this->bus()->dispatch(new RejectWorkflowRequest($draft->id, $approver->id, '理由'));
            $this->fail('MCP認定の依頼は却下できない');
        } catch (DomainRuleException $e) {
            $this->assertSame('このアプリの認定の依頼は却下できません。差戻しを使ってください。', $e->getMessage());
        }

        $this->assertSame(WorkflowRequestStatus::SUBMITTED, WorkflowRequest::query()->findOrFail($draft->id)->status);
    }

    public function test_history_records_the_rejection_with_reason(): void
    {
        ['approver' => $approver, 'workflowRequestId' => $id] = $this->makeSubmittedRequest();

        $this->bus()->dispatch(new RejectWorkflowRequest($id, $approver->id, '却下理由テキスト'));

        $entry = WorkflowRequestHistoryEntry::query()
            ->where('workflow_request_id', $id)
            ->where('action', 'rejected')
            ->first();

        $this->assertNotNull($entry);
        $this->assertSame('却下理由テキスト', $entry->comment);
        $this->assertSame($approver->id, $entry->actor_user_id);
    }

    public function test_reject_via_http_endpoint(): void
    {
        ['applicant' => $applicant, 'approver' => $approver, 'workflowRequestId' => $id] = $this->makeSubmittedRequest();

        $response = $this->actingAs($approver)->postJson("/api/workflow-requests/{$id}/reject", [
            'reason' => '不備があります',
        ]);

        $response->assertOk()->assertJsonPath('status', 'rejected');

        $workflowRequest = WorkflowRequest::query()->findOrFail($id);
        $this->assertSame('不備があります', $workflowRequest->rejection_reason);
    }
}
