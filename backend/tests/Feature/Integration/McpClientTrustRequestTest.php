<?php

namespace Tests\Feature\Integration;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\EventSourcing\Exceptions\DomainRuleException;
use App\Domain\Integration\Commands\TrustMcpClient;
use App\Domain\Integration\Services\McpClientTrustPolicy;
use App\Domain\Workflow\Commands\ApproveWorkflowRequest;
use App\Domain\Workflow\Commands\CancelWorkflowRequest;
use App\Domain\Workflow\Commands\RejectWorkflowRequest;
use App\Domain\Workflow\Commands\ReturnWorkflowRequest;
use App\Models\McpTrustedClient;
use App\Models\McpTrustRequestLink;
use App\Models\RoleAssignment;
use App\Models\Role;
use App\Models\User;
use App\Models\WorkflowRequest;
use App\Models\WorkflowRequestStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsMcpLinkRequests;
use Tests\TestCase;

/**
 * UC-I005: 一般社員が管理者に「このアプリの利用を依頼」し、承認されると組織として認定される(段階B)。
 * 依頼 → 申請(subject_type=mcp_client)→ 承認・却下・差戻し・取消の連鎖を、APIとCommandで通して確かめる。
 * docs/changesets/20261220-trusted-mcp-clients 決定5・決定6・決定8、段階Bの論点(1)〜(5)。
 */
class McpClientTrustRequestTest extends TestCase
{
    use BuildsMcpLinkRequests;
    use RefreshDatabase;

    private const REQUEST_URL = '/api/users/me/integrations/mcp-link-requests/certification-requests';

    private const SHOW_URL = '/api/users/me/integrations/mcp-link-requests';

    private const PURPOSE = '勤怠の打刻をAIアプリから行うため';

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureMcpLink();
    }

    private function admin(string $name = '管理 花子'): User
    {
        $admin = User::factory()->create(['name' => $name]);
        $this->assignRole($admin, Role::query()->firstOrCreate(['code' => Role::ADMIN], ['name' => 'Admin']));

        return $admin;
    }

    /** 権限の無い一般社員。 */
    private function employee(string $name = '一般 太郎'): User
    {
        return User::factory()->create(['name' => $name]);
    }

    private function bus(): CommandBus
    {
        return app(CommandBus::class);
    }

    /** @return \Illuminate\Testing\TestResponse<\Illuminate\Http\JsonResponse> */
    private function requestCertification(User $requester, User $approver, array $claims = [], ?string $purpose = self::PURPOSE)
    {
        $body = ['request' => $this->mcpLinkRequest($claims), 'approver_user_id' => $approver->id];
        if ($purpose !== null) {
            $body['purpose'] = $purpose;
        }

        return $this->actingAs($requester)->postJson(self::REQUEST_URL, $body);
    }

    /** @return array{workflow_request_id: string}|null */
    private function pendingFor(User $user, array $claims = []): ?array
    {
        return $this->actingAs($user)->getJson(self::SHOW_URL.'?request='.urlencode($this->mcpLinkRequest($claims)))
            ->assertOk()->json('data.pending_trust_request');
    }

    /** mcpの検証済み(verified)は既定でtrueのため、認定の効果を見るときは未検証のクレームで判定する。 */
    private function verifiedFor(User $user, array $claims = ['verified' => false]): bool
    {
        return $this->actingAs($user)->getJson(self::SHOW_URL.'?request='.urlencode($this->mcpLinkRequest($claims)))
            ->assertOk()->json('data.verified');
    }

    private function eventCount(string $eventClass): int
    {
        return DB::table('stored_events')->where('event_class', $eventClass)->count();
    }

    /** 依頼を1件出し、申請のIDを返す。 */
    private function submitRequest(User $requester, User $approver, array $claims = []): string
    {
        return $this->requestCertification($requester, $approver, $claims)->assertCreated()->json('data.workflow_request_id');
    }

    // --- 依頼の成立・承認 ---

    public function test_an_employee_requests_and_the_admin_approval_certifies_the_client(): void
    {
        $admin = $this->admin();
        $employee = $this->employee();

        $workflowRequestId = $this->submitRequest($employee, $admin);

        // 申請は統合ワークフローに、subject型(mcp_client・client_id)で提出済みとして残る。
        $workflowRequest = WorkflowRequest::query()->findOrFail($workflowRequestId);
        $this->assertSame('mcp_client', $workflowRequest->subject_type);
        $this->assertSame('client-1', $workflowRequest->subject_id);
        $this->assertNull($workflowRequest->request_type_id);
        $this->assertSame(WorkflowRequestStatus::SUBMITTED, $workflowRequest->status);
        $this->assertSame($employee->id, $workflowRequest->applicant_user_id);
        $this->assertSame($admin->id, $workflowRequest->approver_user_id);
        $this->assertSame(['client_name' => 'Claude', 'redirect_host' => 'claude.ai', 'purpose' => self::PURPOSE], array_intersect_key($workflowRequest->form_data, ['client_name' => 1, 'redirect_host' => 1, 'purpose' => 1]));

        // 依頼中は本人の許可画面に申請IDが出る。まだ認定されていない。
        $this->assertSame(['workflow_request_id' => $workflowRequestId], $this->pendingFor($employee));
        $this->assertFalse($this->verifiedFor($employee));
        $this->assertSame(0, McpTrustedClient::query()->count());

        $this->bus()->dispatch(new ApproveWorkflowRequest(workflowRequestId: $workflowRequestId, approvedByUserId: $admin->id));

        // 承認で認定される。操作主体は承認者。許可画面は認定済みとして表示する。
        $row = McpTrustedClient::query()->findOrFail('client-1');
        $this->assertSame('Claude', $row->client_name);
        $this->assertSame('claude.ai', $row->redirect_host);
        $this->assertSame($admin->id, $row->trusted_by_user_id);
        $this->assertSame(1, $this->eventCount('mcp_client.trusted'));
        $this->assertNull($this->pendingFor($employee));
        $this->assertTrue($this->verifiedFor($employee));
        $this->assertSame(WorkflowRequestStatus::APPROVED, $workflowRequest->refresh()->status);

        // 申請の詳細(subject)には依頼の内容が出る。
        $this->actingAs($employee)->getJson('/api/workflow-requests/'.$workflowRequestId)
            ->assertOk()
            ->assertJsonPath('subject.type', 'mcp_client')
            ->assertJsonPath('subject.client_name', 'Claude')
            ->assertJsonPath('subject.redirect_host', 'claude.ai');
    }

    /**
     * MCPクライアントの認定の依頼は却下できない(差戻しを使う。changeset 20261224-rejection-final-state 決定2)。
     * 却下の拒否で、申請は承認待ちのまま残り、認定もされない。
     */
    public function test_rejecting_a_certification_request_is_refused_and_does_not_certify(): void
    {
        $admin = $this->admin();
        $employee = $this->employee();
        $workflowRequestId = $this->submitRequest($employee, $admin);

        try {
            $this->bus()->dispatch(new RejectWorkflowRequest(workflowRequestId: $workflowRequestId, rejectedByUserId: $admin->id, reason: '利用範囲を確認してから'));
            $this->fail('MCP認定の依頼が却下できてしまった。');
        } catch (DomainRuleException $exception) {
            $this->assertSame('このアプリの認定の依頼は却下できません。差戻しを使ってください。', $exception->getMessage());
        }

        $this->assertSame(WorkflowRequestStatus::SUBMITTED, WorkflowRequest::query()->findOrFail($workflowRequestId)->status);
        $this->assertSame(0, McpTrustedClient::query()->count());
        $this->assertSame(0, $this->eventCount('mcp_client.trusted'));
        $this->assertSame(McpTrustRequestLink::STATUS_PENDING, McpTrustRequestLink::query()->findOrFail($workflowRequestId)->status);
        $this->assertFalse($this->verifiedFor($employee));
    }

    public function test_returning_does_not_certify(): void
    {
        $admin = $this->admin();
        $employee = $this->employee();
        $workflowRequestId = $this->submitRequest($employee, $admin);

        $this->bus()->dispatch(new ReturnWorkflowRequest(workflowRequestId: $workflowRequestId, returnedByUserId: $admin->id, comment: '目的を詳しく'));

        $this->assertSame(0, McpTrustedClient::query()->count());
        $this->assertSame(McpTrustRequestLink::STATUS_RETURNED, McpTrustRequestLink::query()->findOrFail($workflowRequestId)->status);
        $this->assertNull($this->pendingFor($employee));
    }

    public function test_withdrawing_before_approval_does_not_certify_and_frees_the_request_slot(): void
    {
        $admin = $this->admin();
        $employee = $this->employee();
        $workflowRequestId = $this->submitRequest($employee, $admin);

        $this->bus()->dispatch(new CancelWorkflowRequest(workflowRequestId: $workflowRequestId, cancelledByUserId: $employee->id, reason: '不要になった'));

        $this->assertSame(0, McpTrustedClient::query()->count());
        $this->assertSame(McpTrustRequestLink::STATUS_WITHDRAWN, McpTrustRequestLink::query()->findOrFail($workflowRequestId)->status);
        $this->assertNull($this->pendingFor($employee));

        // 取り下げた後は、同じクライアントをもう一度依頼できる。
        $this->submitRequest($employee, $admin);
        $this->assertSame(2, WorkflowRequest::query()->where('subject_type', 'mcp_client')->count());
    }

    // --- 二重・冪等 ---

    public function test_approving_after_the_client_was_certified_directly_does_not_trust_it_twice(): void
    {
        $admin = $this->admin();
        $employee = $this->employee();
        $workflowRequestId = $this->submitRequest($employee, $admin);

        // 依頼の承認前に、管理者が許可画面などから直接認定している。
        $this->bus()->dispatch(new TrustMcpClient(clientId: 'client-1', clientName: 'Claude', redirectHost: 'claude.ai', trustedByUserId: $admin->id));
        $this->assertSame(1, $this->eventCount('mcp_client.trusted'));

        $this->bus()->dispatch(new ApproveWorkflowRequest(workflowRequestId: $workflowRequestId, approvedByUserId: $admin->id));

        $this->assertSame(1, $this->eventCount('mcp_client.trusted'));
        $this->assertSame(1, McpTrustedClient::query()->count());
    }

    public function test_a_duplicate_request_by_the_same_employee_for_the_same_client_is_refused(): void
    {
        $admin = $this->admin();
        $employee = $this->employee();
        $this->submitRequest($employee, $admin);

        $this->requestCertification($employee, $admin)
            ->assertUnprocessable()
            ->assertJsonPath('message', fn ($message) => is_string($message) && $message !== '');
        $this->assertSame(1, WorkflowRequest::query()->where('subject_type', 'mcp_client')->count());
    }

    public function test_another_employee_can_request_the_same_client(): void
    {
        $admin = $this->admin();
        $this->submitRequest($this->employee('一般 太郎'), $admin);
        $this->submitRequest($this->employee('一般 次郎'), $admin);

        $this->assertSame(2, WorkflowRequest::query()->where('subject_type', 'mcp_client')->count());
    }

    public function test_a_request_for_a_certified_client_is_refused(): void
    {
        $admin = $this->admin();
        $employee = $this->employee();
        $this->bus()->dispatch(new TrustMcpClient(clientId: 'client-1', clientName: 'Claude', redirectHost: 'claude.ai', trustedByUserId: $admin->id));

        $this->requestCertification($employee, $admin)->assertUnprocessable()->assertJsonPath('message', fn ($message) => is_string($message) && $message !== '');
        $this->assertSame(0, WorkflowRequest::query()->where('subject_type', 'mcp_client')->count());
    }

    // --- 依頼の判定(Handler)---

    public function test_an_approver_without_the_trust_permission_is_refused(): void
    {
        $this->admin();
        $employee = $this->employee();
        $otherEmployee = $this->employee('一般 次郎');

        $this->requestCertification($employee, $otherEmployee)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['approver_user_id']);
        $this->assertSame(0, WorkflowRequest::query()->where('subject_type', 'mcp_client')->count());
    }

    public function test_a_holder_of_the_trust_permission_cannot_request_and_is_refused(): void
    {
        $admin = $this->admin();
        $otherAdmin = $this->admin('管理 次郎');

        // 管理権限を持つ本人は依頼せず直接認定する。
        $this->requestCertification($admin, $otherAdmin)->assertUnprocessable()->assertJsonPath('message', fn ($message) => is_string($message) && $message !== '');
        $this->assertSame(0, WorkflowRequest::query()->where('subject_type', 'mcp_client')->count());
    }

    public function test_the_purpose_is_required(): void
    {
        $admin = $this->admin();
        $employee = $this->employee();

        $this->requestCertification($employee, $admin, purpose: null)->assertUnprocessable()->assertJsonValidationErrors(['purpose']);
    }

    public function test_the_request_is_bound_to_the_client_id_of_the_signed_claims(): void
    {
        $admin = $this->admin();
        $employee = $this->employee();

        // 別のクライアント(client-2)のJWTで依頼すると、そのclient_idの依頼になる(ボディでclient_idを受けない)。
        $this->submitRequest($employee, $admin, ['client_id' => 'client-2', 'client_name' => 'Other', 'redirect_host' => 'other.example.test']);

        $workflowRequest = WorkflowRequest::query()->where('subject_type', 'mcp_client')->sole();
        $this->assertSame('client-2', $workflowRequest->subject_id);
        $this->assertSame('other.example.test', $workflowRequest->form_data['redirect_host']);

        $this->bus()->dispatch(new ApproveWorkflowRequest(workflowRequestId: $workflowRequest->id, approvedByUserId: $admin->id));
        $this->assertNotNull(McpTrustedClient::query()->whereKey('client-2')->first());
        $this->assertNull(McpTrustedClient::query()->whereKey('client-1')->first());
    }

    public function test_a_forged_or_unsigned_request_is_refused(): void
    {
        $admin = $this->admin();
        $employee = $this->employee();

        $this->actingAs($employee)->postJson(self::REQUEST_URL, [
            'request' => $this->mcpLinkRequest([], key: 'wrong-key-0123456789abcdef0123456789abcd'),
            'approver_user_id' => $admin->id,
            'purpose' => self::PURPOSE,
        ])->assertUnprocessable()->assertJsonValidationErrors(['request']);
    }

    // --- 承認時の権限(Reactor)---

    public function test_the_approval_fails_when_the_approver_has_lost_the_trust_permission(): void
    {
        $admin = $this->admin();
        $employee = $this->employee();
        $workflowRequestId = $this->submitRequest($employee, $admin);

        // 依頼の後で、承認者の管理権限が外れた。
        RoleAssignment::query()->where('subject_id', $admin->id)->delete();

        try {
            $this->bus()->dispatch(new ApproveWorkflowRequest(workflowRequestId: $workflowRequestId, approvedByUserId: $admin->id));
            $this->fail('承認者に権限が無いのに承認できてしまった。');
        } catch (DomainRuleException $exception) {
            $this->assertStringContainsString('mcp_client.trust', $exception->getMessage());
        }

        // 承認ごと巻き戻る: 申請は提出済みのまま、認定もされない。
        $this->assertSame(WorkflowRequestStatus::SUBMITTED, WorkflowRequest::query()->findOrFail($workflowRequestId)->status);
        $this->assertSame(0, McpTrustedClient::query()->count());
        $this->assertSame(0, $this->eventCount('workflow_request.approved'));
    }

    /** 承認者が権限を失っていても、差戻し(承認以外の操作)はできる。認定はされない。 */
    public function test_the_approver_who_lost_the_permission_can_still_return(): void
    {
        $admin = $this->admin();
        $employee = $this->employee();
        $workflowRequestId = $this->submitRequest($employee, $admin);

        RoleAssignment::query()->where('subject_id', $admin->id)->delete();

        $this->bus()->dispatch(new ReturnWorkflowRequest(workflowRequestId: $workflowRequestId, returnedByUserId: $admin->id, comment: '対象外'));

        $this->assertSame(WorkflowRequestStatus::RETURNED, WorkflowRequest::query()->findOrFail($workflowRequestId)->status);
        $this->assertSame(0, McpTrustedClient::query()->count());
    }

    /** 承認された依頼は、依頼中(下書き・承認待ち)の対応表から外れる。 */
    public function test_the_certification_request_link_is_no_longer_open_after_approval(): void
    {
        $admin = $this->admin();
        $employee = $this->employee();
        $workflowRequestId = $this->submitRequest($employee, $admin);
        $this->bus()->dispatch(new ApproveWorkflowRequest(workflowRequestId: $workflowRequestId, approvedByUserId: $admin->id));

        $this->assertSame(0, McpTrustRequestLink::query()->open()->count());
        $this->assertSame(McpClientTrustPolicy::SUBJECT_TYPE, WorkflowRequest::query()->findOrFail($workflowRequestId)->subject_type);
    }

    /**
     * 連携(AIアプリの限定トークン)からは、MCPクライアントの認定の依頼を承認・差戻し・却下できない(画面からのみ)。
     * 判定はHandler(操作経路)で行う。申請は提出済みのまま、認定もされない(変更セット 20261224-mcp-approvals 決定3)。
     */
    public function test_an_integration_token_cannot_approve_return_or_reject_a_certification_request(): void
    {
        $admin = $this->admin();
        $workflowRequestId = $this->submitRequest($this->employee(), $admin);
        $plain = $admin->createToken('mcp', ['approvals:self:read', 'approvals:self:decide'])->plainTextToken;
        $this->app['auth']->forgetGuards();

        $this->withToken($plain)->postJson("/api/workflow-requests/{$workflowRequestId}/approve")
            ->assertUnprocessable()
            ->assertJsonPath('message', 'このアプリの認定は、連携からは承認できません。画面から行ってください。');
        $this->withToken($plain)->postJson("/api/workflow-requests/{$workflowRequestId}/return", ['comment' => '差戻し'])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'このアプリの認定は、連携からは差戻しできません。画面から行ってください。');
        $this->withToken($plain)->postJson("/api/workflow-requests/{$workflowRequestId}/reject", ['reason' => '却下'])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'このアプリの認定は、連携からは却下できません。画面から行ってください。');

        $this->assertSame('submitted', WorkflowRequest::query()->findOrFail($workflowRequestId)->status);
        $this->assertSame(0, $this->eventCount('workflow_request.approved'));
    }

    /** 画面(フルアクセス)からは、同じ依頼を承認できる(従来どおり)。 */
    public function test_the_certification_request_can_still_be_approved_from_the_web(): void
    {
        $admin = $this->admin();
        $workflowRequestId = $this->submitRequest($this->employee(), $admin);

        $this->actingAs($admin)->postJson("/api/workflow-requests/{$workflowRequestId}/approve")->assertOk();

        $this->assertSame(1, $this->eventCount('workflow_request.approved'));
    }
}
