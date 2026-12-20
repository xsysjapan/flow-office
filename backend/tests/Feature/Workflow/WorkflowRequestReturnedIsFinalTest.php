<?php

namespace Tests\Feature\Workflow;

use App\Models\Attachment;
use App\Models\RequestType;
use App\Models\User;
use App\Models\WorkflowRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\Support\CreatesRequestTypes;
use Tests\TestCase;
use Tests\Support\GrantsApprovalPermission;

/**
 * 差戻しは申請(ワークフロー)の最終の結果。提出・取消はできず、再申請は「申請し直す」で新しいワークフローになる
 * (changeset 20261128-returned-is-final、docs/10 UC-W004)。汎用の申請種別のシナリオ。
 */
class WorkflowRequestReturnedIsFinalTest extends TestCase
{
    use GrantsApprovalPermission;
    use CreatesRequestTypes;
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
            'requires_attachment' => true,
            'is_active' => true,
        ]);
    }

    public function test_returned_workflow_cannot_be_submitted_or_cancelled(): void
    {
        $id = $this->returnedRequest();

        $this->actingAs($this->applicant)->postJson("/api/workflow-requests/{$id}/submit")->assertStatus(422);
        $this->actingAs($this->applicant)->postJson("/api/workflow-requests/{$id}/cancel", ['reason' => 'やめる'])->assertStatus(422);

        $this->assertSame('returned', WorkflowRequest::query()->findOrFail($id)->status);
    }

    public function test_resubmit_draft_copies_form_data_and_attachments_and_refers_to_the_returned_request(): void
    {
        $id = $this->returnedRequest();

        $response = $this->actingAs($this->applicant)->postJson("/api/workflow-requests/{$id}/resubmit-draft")
            ->assertCreated()
            ->assertJsonPath('status', 'draft')
            ->assertJsonPath('title', '元の申請')
            ->assertJsonPath('form_data.amount', 1200)
            ->assertJsonPath('resubmission_of', $id)
            ->assertJsonPath('resubmission_returned.comment', '金額を確認してください')
            ->assertJsonPath('resubmission_returned.returned_by.id', $this->approver->id);
        $newId = $response->json('id');

        $this->assertNotSame($id, $newId);
        $this->assertSame(1, Attachment::query()->where('owner_type', 'workflow_request')->where('owner_id', $newId)->count());
        $this->assertSame('receipt.pdf', Attachment::query()->where('owner_id', $newId)->value('file_name'));
        // 元の添付は残る。
        $this->assertSame(1, Attachment::query()->where('owner_id', $id)->count());

        // 添付が必須の判定に通り、提出できる。承認まで進められる。
        $this->actingAs($this->applicant)->postJson("/api/workflow-requests/{$newId}/submit", ['approver_user_id' => $this->approver->id])
            ->assertOk()->assertJsonPath('status', 'submitted');
        $this->actingAs($this->approver)->postJson("/api/workflow-requests/{$newId}/approve")
            ->assertOk()->assertJsonPath('status', 'approved');

        // 元は差戻しのまま。
        $this->assertSame('returned', WorkflowRequest::query()->findOrFail($id)->status);
    }

    public function test_resubmit_draft_is_rejected_for_another_user_or_a_non_returned_origin(): void
    {
        $id = $this->returnedRequest();
        $stranger = User::factory()->create();

        $this->actingAs($stranger)->postJson("/api/workflow-requests/{$id}/resubmit-draft")->assertStatus(422);

        $submitted = $this->actingAs($this->applicant)->postJson('/api/workflow-requests', [
            'request_type_code' => $this->requestType->code, 'title' => '申請中', 'form_data' => [],
            'approver_user_id' => $this->approver->id,
        ])->json('id');
        $this->actingAs($this->applicant)->postJson("/api/workflow-requests/{$submitted}/resubmit-draft")->assertStatus(422);

        $this->assertSame(2, WorkflowRequest::query()->count());
    }

    public function test_store_with_resubmission_of_validates_the_origin(): void
    {
        $id = $this->returnedRequest();
        $other = $this->createRequestType([
            'code' => 'other_request', 'name' => '別の申請', 'form_schema' => [],
            'requires_backoffice_task' => false, 'is_active' => true,
        ]);

        // 別の種類。
        $this->actingAs($this->applicant)->postJson('/api/workflow-requests', [
            'request_type_code' => $other->code, 'title' => 'x', 'form_data' => [], 'resubmission_of' => $id,
        ])->assertStatus(422);

        // 同じ種類・同じ申請者・元が差戻し。
        $this->actingAs($this->applicant)->postJson('/api/workflow-requests', [
            'request_type_code' => $this->requestType->code, 'title' => 'x', 'form_data' => [], 'resubmission_of' => $id,
        ])->assertCreated()->assertJsonPath('resubmission_of', $id);
    }

    public function test_store_with_resubmission_of_copies_attachments_and_submits_in_the_following_request(): void
    {
        $id = $this->returnedRequest();

        $newId = $this->actingAs($this->applicant)->postJson('/api/workflow-requests', [
            'request_type_code' => $this->requestType->code, 'title' => '再申請', 'form_data' => ['amount' => 1200],
            'approver_user_id' => $this->approver->id, 'resubmission_of' => $id,
        ])->assertCreated()->json('id');

        $this->assertSame(1, Attachment::query()->where('owner_type', 'workflow_request')->where('owner_id', $newId)->count());
        $this->assertSame('receipt.pdf', Attachment::query()->where('owner_id', $newId)->value('file_name'));
        $this->assertSame(1, Attachment::query()->where('owner_id', $id)->count());

        // 続けて提出しても、添付必須の判定に通る。
        $this->actingAs($this->applicant)->postJson("/api/workflow-requests/{$newId}/submit")
            ->assertOk()->assertJsonPath('status', 'submitted');
    }

    public function test_store_with_resubmission_of_copies_nothing_when_the_origin_has_no_attachments(): void
    {
        $noAttachment = $this->createRequestType([
            'code' => 'plain_request', 'name' => '添付なし', 'form_schema' => [],
            'requires_backoffice_task' => false, 'requires_attachment' => false, 'is_active' => true,
        ]);
        $origin = $this->actingAs($this->applicant)->postJson('/api/workflow-requests', [
            'request_type_code' => $noAttachment->code, 'title' => '元', 'form_data' => [], 'approver_user_id' => $this->approver->id,
        ])->assertCreated()->json('id');
        $this->actingAs($this->applicant)->postJson("/api/workflow-requests/{$origin}/submit")->assertOk();
        $this->actingAs($this->approver)->postJson("/api/workflow-requests/{$origin}/return", ['comment' => '修正'])->assertOk();

        $newId = $this->actingAs($this->applicant)->postJson('/api/workflow-requests', [
            'request_type_code' => $noAttachment->code, 'title' => '再', 'form_data' => [], 'resubmission_of' => $origin,
        ])->assertCreated()->json('id');

        $this->assertSame(0, Attachment::query()->where('owner_type', 'workflow_request')->where('owner_id', $newId)->count());
    }

    public function test_store_with_resubmission_of_is_rejected_for_a_non_returned_or_another_users_origin(): void
    {
        $returned = $this->returnedRequest();
        $stranger = User::factory()->create();

        $this->actingAs($stranger)->postJson('/api/workflow-requests', [
            'request_type_code' => $this->requestType->code, 'title' => 'x', 'form_data' => [], 'resubmission_of' => $returned,
        ])->assertStatus(422);

        $draft = $this->actingAs($this->applicant)->postJson('/api/workflow-requests', [
            'request_type_code' => $this->requestType->code, 'title' => '下書き', 'form_data' => [],
        ])->assertCreated()->json('id');
        $this->actingAs($this->applicant)->postJson('/api/workflow-requests', [
            'request_type_code' => $this->requestType->code, 'title' => 'x', 'form_data' => [], 'resubmission_of' => $draft,
        ])->assertStatus(422);
    }

    public function test_the_same_returned_origin_can_be_resubmitted_twice(): void
    {
        $id = $this->returnedRequest();

        $ids = [];
        foreach ([1, 2] as $n) {
            $ids[] = $newId = $this->actingAs($this->applicant)->postJson('/api/workflow-requests', [
                'request_type_code' => $this->requestType->code, 'title' => "再申請{$n}", 'form_data' => [],
                'approver_user_id' => $this->approver->id, 'resubmission_of' => $id,
            ])->assertCreated()->json('id');
            $this->actingAs($this->applicant)->postJson("/api/workflow-requests/{$newId}/submit")
                ->assertOk()->assertJsonPath('status', 'submitted');
        }

        $this->assertNotSame($ids[0], $ids[1]);
        $this->assertSame(2, WorkflowRequest::query()->where('resubmission_of', $id)->count());
        $this->assertSame('returned', WorkflowRequest::query()->findOrFail($id)->status);
    }

    public function test_resubmit_draft_is_422_when_the_request_type_was_deactivated_after_the_return(): void
    {
        $id = $this->returnedRequest();
        $this->updateRequestType($this->requestType, ['is_active' => false]);

        $this->actingAs($this->applicant)->postJson("/api/workflow-requests/{$id}/resubmit-draft")
            ->assertUnprocessable()
            ->assertJsonPath('message', '申請種別 [general_request] は存在しないか無効です。');

        $this->assertSame(1, WorkflowRequest::query()->count());
        $this->assertSame('returned', WorkflowRequest::query()->findOrFail($id)->status);
    }

    public function test_store_with_an_unknown_request_type_code_is_422(): void
    {
        $this->actingAs($this->applicant)->postJson('/api/workflow-requests', [
            'request_type_code' => 'no_such_request_type', 'title' => 'x', 'form_data' => [],
        ])
            ->assertUnprocessable()
            ->assertJsonPath('message', '申請種別 [no_such_request_type] は存在しないか無効です。');

        $this->assertSame(0, WorkflowRequest::query()->count());
    }

    private function returnedRequest(): string
    {
        $draft = $this->actingAs($this->applicant)->postJson('/api/workflow-requests', [
            'request_type_code' => $this->requestType->code,
            'title' => '元の申請',
            'form_data' => ['amount' => 1200],
            'approver_user_id' => $this->approver->id,
        ])->assertCreated()->json('id');

        $this->actingAs($this->applicant)->postJson('/api/attachments', [
            'owner_type' => 'workflow_request',
            'owner_id' => $draft,
            'file' => UploadedFile::fake()->create('receipt.pdf', 10),
        ])->assertCreated();

        $this->actingAs($this->applicant)->postJson("/api/workflow-requests/{$draft}/submit")->assertOk();
        $this->actingAs($this->approver)->postJson("/api/workflow-requests/{$draft}/return", ['comment' => '金額を確認してください'])->assertOk();

        return $draft;
    }
}
