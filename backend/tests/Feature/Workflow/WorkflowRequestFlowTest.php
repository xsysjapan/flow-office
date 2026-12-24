<?php

namespace Tests\Feature\Workflow;

use App\Domain\Workflow\Support\RequestTypeIds;
use App\Models\BackOfficeTask;
use App\Models\RequestType;
use App\Models\Role;
use App\Models\User;
use App\Models\WorkflowRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Tests\Support\CreatesRequestTypes;
use Tests\Support\GrantsApprovalPermission;
use Tests\TestCase;

/**
 * UC-W002〜UC-W005 + UC-B001: 汎用申請の作成から承認、バックオフィスタスク自動生成まで。
 */
class WorkflowRequestFlowTest extends TestCase
{
    use CreatesRequestTypes;
    use GrantsApprovalPermission;
    use RefreshDatabase;

    public function test_draft_submit_approve_creates_backoffice_task(): void
    {
        $applicant = User::factory()->create();
        $approver = $this->createApprover();

        $requestType = $this->createRequestType([
            'code' => 'business_card',
            'name' => '名刺申請',
            'form_schema' => [['key' => 'amount', 'label' => '金額', 'type' => 'number', 'required' => true]],
            'requires_backoffice_task' => true,
            'backoffice_task_type' => 'business_card',
            'backoffice_department' => '経理部',
            'is_active' => true,
        ]);

        $draftResponse = $this->actingAs($applicant)->postJson('/api/workflow-requests', [
            'request_type_code' => $requestType->code,
            'title' => 'タクシー代',
            'form_data' => ['amount' => 1200],
            'approver_user_id' => $approver->id,
        ]);
        $draftResponse->assertCreated();
        $workflowRequestId = $draftResponse->json('id');
        $draftResponse->assertJsonPath('status', 'draft');

        $submitResponse = $this->actingAs($applicant)
            ->postJson("/api/workflow-requests/{$workflowRequestId}/submit");
        $submitResponse->assertOk()->assertJsonPath('status', 'submitted');

        // 承認依頼の通知には、この申請の詳細画面へのリンクが付く。
        $approverNotifications = $this->actingAs($approver)->getJson('/api/notifications/mine')->json('data');
        $this->assertStringEndsWith("/requests/{$workflowRequestId}", $approverNotifications[0]['detail_url']);

        $approveResponse = $this->actingAs($approver)
            ->postJson("/api/workflow-requests/{$workflowRequestId}/approve");
        $approveResponse->assertOk()->assertJsonPath('status', 'approved');

        // 承認完了の通知にも同じ申請の詳細画面へのリンクが付く。
        $applicantNotifications = $this->actingAs($applicant)->getJson('/api/notifications/mine')->json('data');
        $this->assertStringEndsWith("/requests/{$workflowRequestId}", $applicantNotifications[0]['detail_url']);

        $task = BackOfficeTask::query()->where('source_id', $workflowRequestId)->first();
        $this->assertNotNull($task, 'バックオフィスタスクが自動生成されていること');
        $this->assertSame('not_started', $task->status);
        $this->assertSame('経理部', $task->assigned_department);
    }

    public function test_only_designated_approver_can_approve(): void
    {
        $applicant = User::factory()->create();
        $approver = $this->createApprover();
        $stranger = User::factory()->create();

        $requestType = $this->createRequestType([
            'code' => 'general_request',
            'name' => '一般申請',
            'form_schema' => [],
            'requires_backoffice_task' => false,
            'is_active' => true,
        ]);

        $draft = $this->actingAs($applicant)->postJson('/api/workflow-requests', [
            'request_type_code' => $requestType->code,
            'title' => 'テスト申請',
            'form_data' => [],
            'approver_user_id' => $approver->id,
        ])->json();

        $this->actingAs($applicant)->postJson("/api/workflow-requests/{$draft['id']}/submit");

        $response = $this->actingAs($stranger)->postJson("/api/workflow-requests/{$draft['id']}/approve");

        $response->assertStatus(422);
    }

    public function test_submitting_with_self_as_approver_skips_approval(): void
    {
        $applicant = User::factory()->create();
        // 自己承認は承認の権限(approval.execute)があるときだけ。
        $this->grantApprovalPermission($applicant, 'global');

        $requestType = $this->createRequestType([
            'code' => 'general_request',
            'name' => '一般申請',
            'form_schema' => [],
            'requires_backoffice_task' => false,
            'is_active' => true,
        ]);

        $draft = $this->actingAs($applicant)->postJson('/api/workflow-requests', [
            'request_type_code' => $requestType->code,
            'title' => 'テスト申請',
            'form_data' => [],
            'approver_user_id' => $applicant->id,
        ])->json();

        $submitResponse = $this->actingAs($applicant)
            ->postJson("/api/workflow-requests/{$draft['id']}/submit");

        // 承認者に自分自身を指定した場合、承認待ちを経由せず提出と同時に承認済みになる。
        $submitResponse->assertOk()->assertJsonPath('status', 'approved');

        // 自分自身への「承認してください」通知は送られない。
        $notifications = $this->actingAs($applicant)->getJson('/api/notifications/mine')->json('data');
        $this->assertCount(0, $notifications);
    }

    public function test_submitting_with_self_as_approver_without_the_permission_is_rejected(): void
    {
        $applicant = User::factory()->create();
        $requestType = $this->createRequestType([
            'code' => 'general_request',
            'name' => '一般申請',
            'form_schema' => [],
            'requires_backoffice_task' => false,
            'is_active' => true,
        ]);
        $draft = $this->actingAs($applicant)->postJson('/api/workflow-requests', [
            'request_type_code' => $requestType->code,
            'title' => 'テスト申請',
            'form_data' => [],
            'approver_user_id' => $applicant->id,
        ])->json();
        $this->revokeApprovalBaseline($applicant);

        $this->postJson("/api/workflow-requests/{$draft['id']}/submit")
            ->assertStatus(422)->assertJsonValidationErrors(['approver_user_id']);
        $this->assertSame('draft', WorkflowRequest::query()->findOrFail($draft['id'])->status);

        // approval_task スコープのみでも、承認ルートと同じ範囲なので自己承認できる。
        $this->grantApprovalPermission($applicant, 'approval_task');
        $this->postJson("/api/workflow-requests/{$draft['id']}/submit")
            ->assertOk()->assertJsonPath('status', 'approved');
    }

    public function test_show_includes_attachments(): void
    {
        $applicant = User::factory()->create();
        $requestType = $this->createRequestType([
            'code' => 'general_request',
            'name' => '一般申請',
            'form_schema' => [],
            'requires_backoffice_task' => false,
            'is_active' => true,
        ]);

        $draft = $this->actingAs($applicant)->postJson('/api/workflow-requests', [
            'request_type_code' => $requestType->code,
            'title' => 'テスト申請',
            'form_data' => [],
        ])->json();

        $file = UploadedFile::fake()->create('receipt.pdf', 10);
        $this->actingAs($applicant)->postJson('/api/attachments', [
            'owner_type' => 'workflow_request',
            'owner_id' => $draft['id'],
            'file' => $file,
        ])->assertCreated();

        $response = $this->actingAs($applicant)->getJson("/api/workflow-requests/{$draft['id']}");
        $response->assertOk();
        $this->assertCount(1, $response->json('attachments'));
        $this->assertSame('receipt.pdf', $response->json('attachments.0.file_name'));
    }

    public function test_history_is_visible_to_applicant_and_approver_but_not_a_stranger(): void
    {
        $applicant = User::factory()->create();
        $approver = $this->createApprover();
        $stranger = User::factory()->create();

        $requestType = $this->createRequestType([
            'code' => 'general_request',
            'name' => '一般申請',
            'form_schema' => [],
            'requires_backoffice_task' => false,
            'is_active' => true,
        ]);

        $draft = $this->actingAs($applicant)->postJson('/api/workflow-requests', [
            'request_type_code' => $requestType->code,
            'title' => 'テスト申請',
            'form_data' => [],
            'approver_user_id' => $approver->id,
        ])->json();

        $this->actingAs($applicant)->postJson("/api/workflow-requests/{$draft['id']}/submit");
        $this->actingAs($approver)->postJson("/api/workflow-requests/{$draft['id']}/return", [
            'comment' => '不備があります',
        ]);

        $history = $this->actingAs($applicant)->getJson("/api/workflow-requests/{$draft['id']}/history");
        $history->assertOk();
        $actions = collect($history->json())->pluck('action');
        $this->assertContains('drafted', $actions);
        $this->assertContains('submitted', $actions);
        $this->assertContains('returned', $actions);

        $returned = collect($history->json())->firstWhere('action', 'returned');
        $this->assertSame('不備があります', $returned['comment']);

        $this->actingAs($approver)->getJson("/api/workflow-requests/{$draft['id']}/history")->assertOk();
        $this->actingAs($stranger)->getJson("/api/workflow-requests/{$draft['id']}/history")->assertForbidden();
    }

    /**
     * @return array{applicant: User, approver: User, requestType: RequestType}
     */
    private function makeApprovableRequestType(): array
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

        return ['applicant' => $applicant, 'approver' => $approver, 'requestType' => $requestType];
    }

    private function createSubmittedRequest(User $applicant, User $approver, RequestType $requestType, string $title = 'テスト申請'): string
    {
        $draft = $this->actingAs($applicant)->postJson('/api/workflow-requests', [
            'request_type_code' => $requestType->code,
            'title' => $title,
            'form_data' => [],
            'approver_user_id' => $approver->id,
        ])->json();

        $this->actingAs($applicant)->postJson("/api/workflow-requests/{$draft['id']}/submit");

        return $draft['id'];
    }

    public function test_index_to_approve_defaults_to_submitted_only(): void
    {
        ['applicant' => $applicant, 'approver' => $approver, 'requestType' => $requestType] = $this->makeApprovableRequestType();

        $pendingId = $this->createSubmittedRequest($applicant, $approver, $requestType, '承認待ち申請');
        $approvedId = $this->createSubmittedRequest($applicant, $approver, $requestType, '承認済み申請');
        $this->actingAs($approver)->postJson("/api/workflow-requests/{$approvedId}/approve");

        $response = $this->actingAs($approver)->getJson('/api/workflow-requests/to-approve');

        $response->assertOk()->assertJsonCount(1, 'data');
        $this->assertSame($pendingId, $response->json('data.0.id'));
    }

    public function test_index_to_approve_filters_by_status(): void
    {
        ['applicant' => $applicant, 'approver' => $approver, 'requestType' => $requestType] = $this->makeApprovableRequestType();

        $this->createSubmittedRequest($applicant, $approver, $requestType, '承認待ち申請');
        $approvedId = $this->createSubmittedRequest($applicant, $approver, $requestType, '承認済み申請');
        $this->actingAs($approver)->postJson("/api/workflow-requests/{$approvedId}/approve");

        $response = $this->actingAs($approver)->getJson('/api/workflow-requests/to-approve?status=approved');

        $response->assertOk()->assertJsonCount(1, 'data');
        $this->assertSame($approvedId, $response->json('data.0.id'));
        $this->assertSame('approved', $response->json('data.0.status'));
    }

    public function test_index_to_approve_status_all_returns_every_status(): void
    {
        ['applicant' => $applicant, 'approver' => $approver, 'requestType' => $requestType] = $this->makeApprovableRequestType();

        $this->createSubmittedRequest($applicant, $approver, $requestType, '承認待ち申請');
        $approvedId = $this->createSubmittedRequest($applicant, $approver, $requestType, '承認済み申請');
        $this->actingAs($approver)->postJson("/api/workflow-requests/{$approvedId}/approve");

        $response = $this->actingAs($approver)->getJson('/api/workflow-requests/to-approve?status=all');

        $response->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_index_to_approve_filters_by_year_month_of_submitted_at(): void
    {
        ['applicant' => $applicant, 'approver' => $approver, 'requestType' => $requestType] = $this->makeApprovableRequestType();

        $matchingId = $this->createSubmittedRequest($applicant, $approver, $requestType, '対象月の申請');
        WorkflowRequest::query()->whereKey($matchingId)->update(['submitted_at' => '2026-06-15 10:00:00']);

        $otherId = $this->createSubmittedRequest($applicant, $approver, $requestType, '別月の申請');
        WorkflowRequest::query()->whereKey($otherId)->update(['submitted_at' => '2026-07-15 10:00:00']);

        $response = $this->actingAs($approver)->getJson('/api/workflow-requests/to-approve?status=all&year_month=2026-06');

        $response->assertOk()->assertJsonCount(1, 'data');
        $this->assertSame($matchingId, $response->json('data.0.id'));
    }

    public function test_index_to_approve_paginates_with_per_page(): void
    {
        ['applicant' => $applicant, 'approver' => $approver, 'requestType' => $requestType] = $this->makeApprovableRequestType();

        for ($i = 0; $i < 3; $i++) {
            $this->createSubmittedRequest($applicant, $approver, $requestType, "申請{$i}");
        }

        $page1 = $this->actingAs($approver)->getJson('/api/workflow-requests/to-approve?per_page=2&page=1');
        $page1->assertOk()->assertJsonCount(2, 'data');
        $this->assertSame(1, $page1->json('meta.current_page'));
        $this->assertSame(2, $page1->json('meta.last_page'));
        $this->assertSame(3, $page1->json('meta.total'));

        $page2 = $this->actingAs($approver)->getJson('/api/workflow-requests/to-approve?per_page=2&page=2');
        $page2->assertOk()->assertJsonCount(1, 'data');
        $this->assertSame(2, $page2->json('meta.current_page'));
    }

    public function test_index_to_approve_never_returns_requests_where_caller_is_not_approver(): void
    {
        ['applicant' => $applicant, 'approver' => $approver, 'requestType' => $requestType] = $this->makeApprovableRequestType();
        $stranger = User::factory()->create();

        $this->createSubmittedRequest($applicant, $approver, $requestType, '他人の承認待ち申請');

        $response = $this->actingAs($stranger)->getJson('/api/workflow-requests/to-approve?status=all');

        $response->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_index_to_approve_status_counts_per_status_and_all_excludes_drafts(): void
    {
        ['applicant' => $applicant, 'approver' => $approver, 'requestType' => $requestType] = $this->makeApprovableRequestType();

        $this->createSubmittedRequest($applicant, $approver, $requestType, '承認待ち申請');

        $approvedId = $this->createSubmittedRequest($applicant, $approver, $requestType, '承認済み申請');
        $this->actingAs($approver)->postJson("/api/workflow-requests/{$approvedId}/approve")->assertOk();

        $returnedId = $this->createSubmittedRequest($applicant, $approver, $requestType, '差戻し申請');
        $this->actingAs($approver)->postJson("/api/workflow-requests/{$returnedId}/return", ['comment' => '修正してください'])->assertOk();

        $cancelledId = $this->createSubmittedRequest($applicant, $approver, $requestType, '取消申請');
        $this->actingAs($applicant)->postJson("/api/workflow-requests/{$cancelledId}/cancel", ['reason' => '不要になった'])->assertOk();

        $rejectedId = $this->createSubmittedRequest($applicant, $approver, $requestType, '却下申請');
        $this->actingAs($approver)->postJson("/api/workflow-requests/{$rejectedId}/reject", ['reason' => '要件を満たしていません'])->assertOk();

        // 承認者に指定されたままの下書き(未提出)は、件数にも status=all の一覧にも含めない。
        $draftId = $this->actingAs($applicant)->postJson('/api/workflow-requests', [
            'request_type_code' => $requestType->code,
            'title' => '下書き申請',
            'form_data' => [],
            'approver_user_id' => $approver->id,
        ])->json('id');

        $counts = [
            'submitted' => 1,
            'approved' => 1,
            'returned' => 1,
            'cancelled' => 1,
            'rejected' => 1,
            'all' => 5, // rejectedを含み、draftを除く
        ];

        $this->actingAs($approver)->getJson('/api/workflow-requests/to-approve')
            ->assertOk()
            ->assertJsonCount(1, 'data');
        $this->assertSame($counts, $this->actingAs($approver)->getJson('/api/workflow-requests/to-approve')->json('meta.status_counts'));

        $all = $this->actingAs($approver)->getJson('/api/workflow-requests/to-approve?status=all&per_page=100');
        $all->assertOk()->assertJsonCount(5, 'data');
        $this->assertNotContains($draftId, collect($all->json('data'))->pluck('id')->all());
        $this->assertSame($counts, $all->json('meta.status_counts'));
    }

    public function test_index_to_approve_status_counts_rejected_is_counted_separately_from_returned(): void
    {
        ['applicant' => $applicant, 'approver' => $approver, 'requestType' => $requestType] = $this->makeApprovableRequestType();

        $rejectedId = $this->createSubmittedRequest($applicant, $approver, $requestType, '却下申請');
        $this->actingAs($approver)->postJson("/api/workflow-requests/{$rejectedId}/reject", ['reason' => '要件を満たしていません'])->assertOk();

        $returnedId = $this->createSubmittedRequest($applicant, $approver, $requestType, '差戻し申請');
        $this->actingAs($approver)->postJson("/api/workflow-requests/{$returnedId}/return", ['comment' => '修正してください'])->assertOk();

        $counts = ['submitted' => 0, 'approved' => 0, 'returned' => 1, 'cancelled' => 0, 'rejected' => 1, 'all' => 2];

        $this->assertSame($counts, $this->actingAs($approver)->getJson('/api/workflow-requests/to-approve?status=rejected')->json('meta.status_counts'));
        $this->actingAs($approver)->getJson('/api/workflow-requests/to-approve?status=rejected')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $rejectedId);
    }

    public function test_index_to_approve_status_counts_follow_year_month_but_not_status_or_page(): void
    {
        ['applicant' => $applicant, 'approver' => $approver, 'requestType' => $requestType] = $this->makeApprovableRequestType();

        $this->travelTo(Carbon::parse('2026-06-15 10:00:00'));
        $juneApprovedId = $this->createSubmittedRequest($applicant, $approver, $requestType, '6月の承認済み申請');
        $this->actingAs($approver)->postJson("/api/workflow-requests/{$juneApprovedId}/approve")->assertOk();
        $this->createSubmittedRequest($applicant, $approver, $requestType, '6月の承認待ち申請');

        $this->travelTo(Carbon::parse('2026-07-15 10:00:00'));
        $this->createSubmittedRequest($applicant, $approver, $requestType, '7月の承認待ち申請');
        $this->travelBack();

        $allMonths = ['submitted' => 2, 'approved' => 1, 'returned' => 0, 'cancelled' => 0, 'rejected' => 0, 'all' => 3];
        $juneOnly = ['submitted' => 1, 'approved' => 1, 'returned' => 0, 'cancelled' => 0, 'rejected' => 0, 'all' => 2];

        $this->assertSame($allMonths, $this->actingAs($approver)->getJson('/api/workflow-requests/to-approve')->json('meta.status_counts'));
        $this->assertSame($allMonths, $this->actingAs($approver)->getJson('/api/workflow-requests/to-approve?status=approved')->json('meta.status_counts'));
        $this->assertSame($juneOnly, $this->actingAs($approver)->getJson('/api/workflow-requests/to-approve?year_month=2026-06')->json('meta.status_counts'));

        // status・pageを変えても、year_monthを適用した件数は変わらない。
        $paged = $this->actingAs($approver)->getJson('/api/workflow-requests/to-approve?status=approved&year_month=2026-06&per_page=1&page=2');
        $paged->assertOk()->assertJsonCount(0, 'data');
        $this->assertSame($juneOnly, $paged->json('meta.status_counts'));
    }

    public function test_index_to_approve_status_counts_do_not_include_other_approvers_requests(): void
    {
        ['applicant' => $applicant, 'approver' => $approver, 'requestType' => $requestType] = $this->makeApprovableRequestType();
        $otherApprover = $this->createApprover();

        $this->createSubmittedRequest($applicant, $otherApprover, $requestType, '他人が承認者の申請');

        $this->assertSame(
            ['submitted' => 0, 'approved' => 0, 'returned' => 0, 'cancelled' => 0, 'rejected' => 0, 'all' => 0],
            $this->actingAs($approver)->getJson('/api/workflow-requests/to-approve?status=all')->json('meta.status_counts'),
        );
        $this->assertSame(
            ['submitted' => 1, 'approved' => 0, 'returned' => 0, 'cancelled' => 0, 'rejected' => 0, 'all' => 1],
            $this->actingAs($otherApprover)->getJson('/api/workflow-requests/to-approve')->json('meta.status_counts'),
        );
    }

    public function test_admin_can_manage_request_types_but_others_cannot(): void
    {
        $admin = User::factory()->create();
        $this->assignRole($admin, Role::query()->create(['code' => Role::ADMIN, 'name' => 'システム管理者']));
        $employee = User::factory()->create();

        $payload = [
            'code' => 'business_card',
            'name' => '名刺申請',
            'form_schema' => [],
            'requires_backoffice_task' => true,
            'backoffice_task_type' => 'business_card',
        ];

        $this->actingAs($employee)->postJson('/api/admin/request-types', $payload)->assertForbidden();
        $created = $this->actingAs($admin)->postJson('/api/admin/request-types', $payload)->assertCreated();
        // IDは code から決まるUUID。廃止した export_amount_field はレスポンスに無い。
        $created->assertJsonPath('id', RequestTypeIds::uuid('business_card'));
        $this->assertArrayNotHasKey('export_amount_field', $created->json());
    }

    public function test_request_types_include_inactive_accepts_only_1_or_0(): void
    {
        $user = User::factory()->create();
        $this->createRequestType(['code' => 'inactive_type', 'name' => '無効な申請', 'form_schema' => [], 'is_active' => false]);
        $this->createRequestType(['code' => 'active_type', 'name' => '有効な申請', 'form_schema' => [], 'is_active' => true]);

        $codes = fn ($response) => array_column($response->json('data') ?? $response->json(), 'code');

        $this->assertContains('inactive_type', $codes($this->actingAs($user)->getJson('/api/request-types?include_inactive=1')->assertOk()));
        foreach (['?include_inactive=0', ''] as $query) {
            $this->assertNotContains('inactive_type', $codes($this->actingAs($user)->getJson('/api/request-types'.$query)->assertOk()));
        }
        $this->actingAs($user)->getJson('/api/request-types?include_inactive=true')->assertStatus(422)->assertJsonValidationErrors('include_inactive');
    }
}
