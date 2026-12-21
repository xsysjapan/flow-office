<?php

namespace Tests\Feature\Mcp;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\FakesContractBackend;
use Tests\Support\ContractFixtures;
use Tests\TestCase;

/**
 * get_my_leave_requests(休暇申請の一覧・kind別)が呼ぶbackendの各 requests/mine の呼び方。
 *
 * 各一覧の応答は backend の契約フィクスチャ(backend/tests/Contracts/mcp/leave_requests_<kind>__limited_token.json、
 * 限定トークン leave:self:read で実際に記録したもの)をフェイクの応答として返し、送ったリクエストは
 * フィクスチャの request と完全一致することを assertSentMatchesContract で確かめる。
 */
class LeaveRequestsToolTest extends TestCase
{
    use FakesContractBackend, RefreshDatabase;

    /** kind => backendの一覧のパス(get_my_leave_requests の KINDS と一致させる) */
    private const PATHS = [
        'paid' => '/paid-leave/requests/mine',
        'special' => '/special-leave/requests/mine',
        'compensatory' => '/compensatory-leave/requests/mine',
        'shift_swap' => '/shift-swap/requests/mine',
    ];

    /** kind => 契約フィクスチャ名(backend/tests/Contracts/mcp/<name>.json) */
    private const CONTRACTS = [
        'paid' => 'leave_requests_paid__limited_token',
        'special' => 'leave_requests_special__limited_token',
        'compensatory' => 'leave_requests_compensatory__limited_token',
        'shift_swap' => 'leave_requests_shift_swap__limited_token',
    ];

    /** 休暇の機能(paid_leave.requests)と振替休日の機能(workflow.requests)を持つ会社の /access/me。 */
    private const ALL_FEATURES = ['attendance', 'attendance.entry', 'attendance.timesheet', 'attendance.clock', 'paid_leave.requests', 'workflow.requests'];

    private function rpc(string $method, array $params = []): TestResponse
    {
        return $this->postJson('/', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object) $params]);
    }

    /** 遅延ロードのツールは execute_tools 経由で呼ぶ。 */
    private function executeOne(string $name, array $arguments): array
    {
        $response = $this->rpc('tools/call', ['name' => 'execute_tools', 'arguments' => ['calls' => [['name' => $name, 'arguments' => (object) $arguments]]]]);
        $response->assertOk();

        return json_decode($this->rpcBody($response)['result']['content'][0]['text'], true)['results'][0];
    }

    /** 各一覧のパスに、契約フィクスチャの実応答を返すフェイクを置く。 */
    private function fakeRequestLists(): void
    {
        foreach (self::CONTRACTS as $name) {
            $this->fakeBackendFromContract($name);
        }
    }

    /** @return list<string> 送信された一覧(requests/mine)のパスのうち、呼ばれたもの */
    private function sentListPaths(): array
    {
        return array_values(array_filter(self::PATHS, fn (string $path) => $this->wasSent('GET', $path)));
    }

    public function test_each_kind_calls_its_own_requests_mine_path_and_returns_the_backend_data(): void
    {
        $this->fakeAccess(features: self::ALL_FEATURES);
        $this->fakeRequestLists();
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        foreach (self::CONTRACTS as $kind => $name) {
            $result = $this->executeOne('get_my_leave_requests', ['kind' => $kind]);

            $this->assertFalse($result['isError'] ?? false, $kind.': '.json_encode($result));
            $this->assertSame(ContractFixtures::response($name)['body'], json_decode($result['content'][0]['text'], true), $kind);
            $this->assertSentMatchesContract($name);
        }

        // 種別ごとに別のパスだけが呼ばれ、種別の取り違え(他種別のパス)が無いこと。
        $this->assertSame(array_values(self::PATHS), $this->sentListPaths());
    }

    public function test_kind_defaults_to_paid_when_omitted(): void
    {
        $this->fakeAccess(features: self::ALL_FEATURES);
        $this->fakeRequestLists();
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $result = $this->executeOne('get_my_leave_requests', []);

        $this->assertFalse($result['isError'] ?? false, json_encode($result));
        $this->assertSame([self::PATHS['paid']], $this->sentListPaths());
    }

    public function test_an_unknown_kind_is_a_validation_error_and_calls_no_backend_list(): void
    {
        $this->fakeAccess(features: self::ALL_FEATURES);
        $this->fakeRequestLists();
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $result = $this->executeOne('get_my_leave_requests', ['kind' => 'unpaid']);

        $this->assertTrue($result['isError'] ?? false, json_encode($result));
        $this->assertStringContainsString('kind は paid・special・compensatory・shift_swap', $result['content'][0]['text']);
        $this->assertSame([], $this->sentListPaths());
    }

    public function test_shift_swap_without_the_workflow_feature_returns_a_notice_and_keeps_the_link(): void
    {
        // 許可(token_scopes)は全部あるが、この会社には振替休日の機能(workflow.requests)が無い。
        $this->fakeAccess(features: ['attendance', 'attendance.entry', 'attendance.timesheet', 'attendance.clock', 'paid_leave.requests']);
        $this->fakeRequestLists();
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $result = $this->executeOne('get_my_leave_requests', ['kind' => 'shift_swap']);

        // 案内であって、エラー(isError)にはしない。backendの403を発生させないため一覧を呼ばない。
        $this->assertFalse($result['isError'] ?? false, json_encode($result));
        $this->assertStringContainsString('この会社では振替休日の申請を利用できません', $result['content'][0]['text']);
        $this->assertFalse($this->wasSent('GET', self::PATHS['shift_swap']));
    }

    public function test_shift_swap_with_the_workflow_feature_calls_the_list(): void
    {
        $this->fakeAccess(features: self::ALL_FEATURES);
        $this->fakeRequestLists();
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $result = $this->executeOne('get_my_leave_requests', ['kind' => 'shift_swap']);

        $this->assertFalse($result['isError'] ?? false, json_encode($result));
        $this->assertSame([self::PATHS['shift_swap']], $this->sentListPaths());
    }

    public function test_leave_kinds_without_the_leave_feature_return_a_notice_and_do_not_call_backend(): void
    {
        // 振替休日の機能はあるが、休暇(paid_leave.requests)の機能が無い。
        $this->fakeAccess(features: ['attendance', 'attendance.entry', 'attendance.timesheet', 'attendance.clock', 'workflow.requests']);
        $this->fakeRequestLists();
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        foreach (['paid', 'special', 'compensatory'] as $kind) {
            $result = $this->executeOne('get_my_leave_requests', ['kind' => $kind]);

            $this->assertFalse($result['isError'] ?? false, $kind.': '.json_encode($result));
            $this->assertStringContainsString('この会社では', $result['content'][0]['text']);
        }
        $this->assertSame([], $this->sentListPaths());
    }

    public function test_is_refused_without_the_leave_scope_and_backend_is_not_called(): void
    {
        $this->fakeAccess(features: self::ALL_FEATURES);
        $this->fakeRequestLists();
        $this->actingAsLinkedUser(['attendance:self:read']);

        $result = $this->executeOne('get_my_leave_requests', ['kind' => 'paid']);

        $this->assertTrue($result['isError'] ?? false, json_encode($result));
        $this->assertSame([], $this->sentListPaths());
    }

    public function test_search_finds_the_requests_tool_by_the_compensatory_and_shift_swap_keywords(): void
    {
        $this->fakeAccess();
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        foreach (['代休', '振替休日'] as $query) {
            $response = $this->callTool('search_tools', ['query' => $query, 'limit' => 50])->assertOk();
            $result = json_decode(json_decode($response->getContent())->result->content[0]->text, true);

            $this->assertTrue($result['ok'], $query);
            $this->assertContains('get_my_leave_requests', array_column($result['tools'], 'name'), $query);
        }
    }

    private function callTool(string $name, array $arguments = []): TestResponse
    {
        return $this->rpc('tools/call', ['name' => $name, 'arguments' => (object) $arguments]);
    }
}
