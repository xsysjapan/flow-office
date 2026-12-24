<?php

namespace Tests\Feature\Mcp;

use App\Mcp\Tools\Approval\ApproveRequestTool;
use App\Models\McpAuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\CallsMcpTools;
use Tests\Concerns\FakesBackend;
use Tests\Concerns\RecordsBackendCalls;
use Tests\TestCase;

/**
 * 承認者の承認系ツール(一覧・詳細・承認・差戻し・却下)。変更セット 20261224-mcp-approvals 決定1〜8。
 * 承認者本人・状態・自己承認・業務連携の申請の却下不可などは backend が判定し、MCPは応答のメッセージを返す。
 */
class ApprovalToolsTest extends TestCase
{
    use CallsMcpTools, FakesBackend, RecordsBackendCalls, RefreshDatabase;

    private const REQUEST_ID = '0190a1b2-0000-7000-8000-000000000301';

    private const REQUEST_PATH = '/workflow-requests/'.self::REQUEST_ID;

    private const LIST_PATH = '*/workflow-requests/to-approve*';

    private function fakeRequest(int $status = 200, array $body = ['id' => self::REQUEST_ID, 'status' => 'submitted']): void
    {
        $this->fakeBackend(['*'.self::REQUEST_PATH.'*' => Http::response($body, $status)]);
    }

    public function test_list_returns_the_pending_requests_with_page_information(): void
    {
        $this->fakeAccess();
        $this->fakeBackend([self::LIST_PATH => Http::response([
            'data' => [['id' => self::REQUEST_ID, 'status' => 'submitted']],
            'meta' => ['current_page' => 1, 'last_page' => 2, 'per_page' => 20, 'total' => 21, 'status_counts' => ['submitted' => 21]],
        ], 200)]);
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $result = $this->decodeOk($this->executeDeferred('list_pending_approvals', []));

        $this->assertSame(21, $result['meta']['total']);
        $this->assertSame(2, $result['meta']['last_page']);
        $this->assertSame(self::REQUEST_ID, $result['data'][0]['id']);
        $calls = $this->backendCallsTo('GET', '/workflow-requests/to-approve');
        $this->assertSame(['per_page' => '20'], $calls[0]['query'], 'status は backend の既定(submitted)に任せ、per_page は既定20');
    }

    public function test_list_passes_the_status_year_month_and_page_when_given(): void
    {
        $this->fakeAccess();
        $this->fakeBackend([self::LIST_PATH => Http::response(['data' => [], 'meta' => ['total' => 0]], 200)]);
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $this->decodeOk($this->executeDeferred('list_pending_approvals', ['status' => 'approved', 'year_month' => '2026-11', 'per_page' => 5, 'page' => 2]));

        $this->assertSame(
            ['status' => 'approved', 'year_month' => '2026-11', 'per_page' => '5', 'page' => '2'],
            $this->backendCallsTo('GET', '/workflow-requests/to-approve')[0]['query'],
        );
    }

    public function test_list_rejects_out_of_range_input_before_calling_backend(): void
    {
        $this->fakeAccess();
        $this->fakeBackend([self::LIST_PATH => Http::response(['data' => []], 200)]);
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $tooMany = $this->executeDeferred('list_pending_approvals', ['per_page' => 101]);
        $badStatus = $this->executeDeferred('list_pending_approvals', ['status' => 'bogus']);
        $badMonth = $this->executeDeferred('list_pending_approvals', ['year_month' => '2026-1']);

        $this->assertTrue($tooMany['isError']);
        $this->assertTrue($badStatus['isError']);
        $this->assertTrue($badMonth['isError']);
        $this->assertSame([], $this->backendCalls());
    }

    public function test_get_fetches_the_request_detail(): void
    {
        $this->fakeAccess();
        $this->fakeRequest(200, ['id' => self::REQUEST_ID, 'status' => 'submitted', 'title' => '11月の有給申請']);
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $result = $this->decodeOk($this->executeDeferred('get_approval_request', ['request_id' => self::REQUEST_ID]));

        $this->assertSame('11月の有給申請', $result['title']);
        $this->assertSame([['method' => 'GET', 'path' => self::REQUEST_PATH, 'query' => [], 'body' => []]], $this->backendCalls());
    }

    public function test_approve_is_direct_destructive_and_posts_without_a_body(): void
    {
        $this->fakeAccess();
        $this->fakeRequest(200, ['id' => self::REQUEST_ID, 'status' => 'approved']);
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $this->assertContains('approve_request', $this->directToolNames());
        $result = $this->decodeOk($this->callDirect('approve_request', ['request_id' => self::REQUEST_ID]));

        $this->assertSame('approved', $result['status']);
        $this->assertSame([['method' => 'POST', 'path' => self::REQUEST_PATH.'/approve', 'query' => [], 'body' => []]], $this->backendCalls());

        $log = McpAuditLog::query()->where('tool_name', 'approve_request')->latest('id')->first();
        $this->assertSame(McpAuditLog::RESULT_SUCCESS, $log->result);
    }

    public function test_approve_states_that_it_cannot_be_undone(): void
    {
        $this->fakeAccess();
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $found = array_column($this->searchTools(''), null, 'name');
        $approve = (new ApproveRequestTool)->toArray();

        $this->assertStringContainsString('承認は取り消せません', $approve['description']);
        $this->assertStringContainsString('get_approval_request', $approve['description']);
        $this->assertTrue($approve['annotations']['destructiveHint']);
        $this->assertContains('approve_request', $this->directToolNames());
        $this->assertArrayNotHasKey('approve_request', $found);
    }

    public function test_a_refusal_for_a_non_approver_is_explained_as_a_permission_matter(): void
    {
        $this->fakeAccess();
        $this->fakeRequest(403, ['message' => 'この申請の承認者ではありません。']);
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $result = $this->callDirect('approve_request', ['request_id' => self::REQUEST_ID]);

        $this->assertTrue($result['isError']);
        $this->assertStringContainsString('承認者本人だけが承認・差戻し・却下できます', $result['text']);
        $this->assertStringContainsString('この申請の承認者ではありません。', $result['text']);
    }

    public function test_a_second_approval_is_refused_with_the_backend_message(): void
    {
        $this->fakeAccess();
        $this->fakeRequest(422, ['message' => 'この申請は既に承認されています。']);
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $result = $this->callDirect('approve_request', ['request_id' => self::REQUEST_ID]);

        $this->assertTrue($result['isError']);
        $this->assertStringContainsString('HTTP 422', $result['text']);
        $this->assertStringContainsString('この申請は既に承認されています。', $result['text']);
    }

    public function test_return_requires_a_comment_and_posts_it(): void
    {
        $this->fakeAccess();
        $this->fakeRequest(200, ['id' => self::REQUEST_ID, 'status' => 'returned']);
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $missing = $this->executeDeferred('return_request', ['request_id' => self::REQUEST_ID]);
        $this->assertTrue($missing['isError']);
        $this->assertSame([], $this->backendCalls());

        $this->decodeOk($this->executeDeferred('return_request', ['request_id' => self::REQUEST_ID, 'comment' => '金額を確認してください']));

        $this->assertSame([['method' => 'POST', 'path' => self::REQUEST_PATH.'/return', 'query' => [], 'body' => ['comment' => '金額を確認してください']]], $this->backendCalls());
    }

    public function test_reject_requires_a_reason_and_posts_it(): void
    {
        $this->fakeAccess();
        $this->fakeRequest(200, ['id' => self::REQUEST_ID, 'status' => 'rejected']);
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $missing = $this->executeDeferred('reject_request', ['request_id' => self::REQUEST_ID]);
        $this->assertTrue($missing['isError']);
        $this->assertSame([], $this->backendCalls());

        $this->decodeOk($this->executeDeferred('reject_request', ['request_id' => self::REQUEST_ID, 'reason' => '対象外の申請']));

        $this->assertSame([['method' => 'POST', 'path' => self::REQUEST_PATH.'/reject', 'query' => [], 'body' => ['reason' => '対象外の申請']]], $this->backendCalls());
    }

    public function test_rejecting_a_certification_request_is_refused_with_the_guidance_to_return_it(): void
    {
        $this->fakeAccess();
        $this->fakeRequest(422, ['message' => 'このアプリの認定の依頼は却下できません。差戻しを使ってください。']);
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $result = $this->executeDeferred('reject_request', ['request_id' => self::REQUEST_ID, 'reason' => 'x']);

        $this->assertTrue($result['isError']);
        $this->assertStringContainsString('差戻しを使ってください', $result['text']);
    }

    public function test_rejecting_a_business_linked_request_is_passed_to_the_backend_and_the_reason_is_posted(): void
    {
        $this->fakeAccess();
        $this->fakeRequest(200, ['id' => self::REQUEST_ID, 'status' => 'rejected']);
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $this->decodeOk($this->executeDeferred('reject_request', ['request_id' => self::REQUEST_ID, 'reason' => '日程が重なります']));

        $this->assertSame([['method' => 'POST', 'path' => self::REQUEST_PATH.'/reject', 'query' => [], 'body' => ['reason' => '日程が重なります']]], $this->backendCalls());
    }

    public function test_a_company_without_the_workflow_feature_shows_no_approval_tool(): void
    {
        $this->fakeAccess(features: ['attendance', 'attendance.entry']);
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $direct = $this->directToolNames();
        $deferred = array_column($this->searchTools(''), 'name');

        foreach (['list_pending_approvals', 'get_approval_request', 'approve_request', 'return_request', 'reject_request'] as $name) {
            $this->assertNotContains($name, $direct, $name);
            $this->assertNotContains($name, $deferred, $name);
        }
    }

    public function test_a_user_without_the_approval_permission_gets_no_approval_tool_and_no_call(): void
    {
        $this->fakeAccess(permissions: ['attendance.read', 'attendance.update']);
        $this->fakeRequest();
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $deferred = array_column($this->searchTools(''), 'name');
        $this->assertNotContains('list_pending_approvals', $deferred);
        $this->assertNotContains('get_approval_request', $deferred);
        $this->assertNotContains('approve_request', $this->directToolNames());

        $result = $this->executeDeferred('return_request', ['request_id' => self::REQUEST_ID, 'comment' => 'x']);
        $this->assertTrue($result['isError']);
        $this->assertSame([], $this->backendCalls());
    }

    public function test_a_token_with_only_the_read_scope_can_list_but_not_decide(): void
    {
        $this->fakeAccess();
        $this->fakeBackend([self::LIST_PATH => Http::response(['data' => []], 200)]);
        $this->fakeRequest();
        $this->actingAsLinkedUser(['approvals:self:read']);

        $this->decodeOk($this->executeDeferred('list_pending_approvals', []));
        $this->assertCount(1, $this->backendCallsTo('GET', '/workflow-requests/to-approve'));

        $this->assertNotContains('approve_request', $this->directToolNames());
        $result = $this->executeDeferred('reject_request', ['request_id' => self::REQUEST_ID, 'reason' => 'x']);
        $this->assertTrue($result['isError']);
        $this->assertCount(0, $this->backendCallsTo('POST', self::REQUEST_PATH.'/reject'));
    }

    public function test_a_token_with_only_the_decide_scope_is_not_refused_with_403_on_approve(): void
    {
        $this->fakeAccess();
        $this->fakeRequest(200, ['id' => self::REQUEST_ID, 'status' => 'approved']);
        $this->actingAsLinkedUser(['approvals:self:decide']);

        $result = $this->callDirect('approve_request', ['request_id' => self::REQUEST_ID]);

        $this->assertFalse($result['isError'], $result['text']);
    }

    public function test_the_read_tools_are_read_only_and_idempotent_and_return_and_reject_are_deferred(): void
    {
        $this->fakeAccess();
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $found = array_column($this->searchTools(''), null, 'name');
        foreach (['list_pending_approvals', 'get_approval_request'] as $name) {
            $this->assertTrue($found[$name]['annotations']['readOnlyHint'], $name);
            $this->assertTrue($found[$name]['annotations']['idempotentHint'], $name);
        }
        foreach (['return_request', 'reject_request'] as $name) {
            $this->assertArrayHasKey($name, $found);
            $this->assertFalse($found[$name]['annotations']['destructiveHint'] ?? false, $name);
        }
    }

    public function test_a_self_approval_is_not_refused_by_mcp_and_returns_the_backend_result(): void
    {
        // 申請者本人が承認者の申請の可否は既存の判定(backend)のまま。MCPは独自の拒否を入れず、backendの応答をそのまま返す。
        $this->fakeAccess();
        $this->fakeRequest(200, ['id' => self::REQUEST_ID, 'status' => 'approved']);
        $this->actingAsLinkedUser(['approvals:self:decide']);

        $result = $this->callDirect('approve_request', ['request_id' => self::REQUEST_ID]);

        $this->assertFalse($result['isError'], $result['text']);
        $this->assertStringContainsString('approved', $result['text']);
        $this->assertSame([['method' => 'POST', 'path' => self::REQUEST_PATH.'/approve', 'query' => [], 'body' => []]], $this->backendCalls());
    }

    public function test_a_self_approval_refused_by_backend_is_returned_with_the_backend_message(): void
    {
        $this->fakeAccess();
        $this->fakeRequest(422, ['message' => '自分自身を承認者にするには、承認を実行する権限が必要です。']);
        $this->actingAsLinkedUser(['approvals:self:decide']);

        $result = $this->callDirect('approve_request', ['request_id' => self::REQUEST_ID]);

        $this->assertTrue($result['isError']);
        $this->assertStringContainsString('自分自身を承認者にするには、承認を実行する権限が必要です。', $result['text']);
    }

    public function test_return_and_reject_on_a_non_submitted_request_are_refused_with_the_backend_message(): void
    {
        $this->fakeAccess();
        $this->actingAsLinkedUser(['approvals:self:decide']);

        $this->fakeRequest(422, ['message' => '提出済みの申請のみ差戻しできます。']);
        $returned = $this->executeDeferred('return_request', ['request_id' => self::REQUEST_ID, 'comment' => 'x']);
        $this->assertTrue($returned['isError']);
        $this->assertStringContainsString('HTTP 422', $returned['text']);
        $this->assertStringContainsString('提出済みの申請のみ差戻しできます。', $returned['text']);

        $this->fakeRequest(422, ['message' => '提出済みの申請のみ却下できます。']);
        $rejected = $this->executeDeferred('reject_request', ['request_id' => self::REQUEST_ID, 'reason' => 'x']);
        $this->assertTrue($rejected['isError']);
        $this->assertStringContainsString('HTTP 422', $rejected['text']);
        $this->assertStringContainsString('提出済みの申請のみ却下できます。', $rejected['text']);
    }
}
