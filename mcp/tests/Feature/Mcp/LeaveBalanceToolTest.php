<?php

namespace Tests\Feature\Mcp;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\FakesContractBackend;
use Tests\Support\ContractFixtures;
use Tests\TestCase;

/**
 * get_my_leave_balance(休暇の残数: 有給・特別休暇・代休)が呼ぶbackendの GET /leave/balance/mine の呼び方と応答の扱い。
 * 応答は backend の契約フィクスチャ(leave_balance__limited_token)から作る(手書きの応答を使わない)。
 */
class LeaveBalanceToolTest extends TestCase
{
    use FakesContractBackend, RefreshDatabase;

    private const CONTRACT = 'leave_balance__limited_token';

    /** 休暇残数のFeature(backendの GET /leave/balance/mine の feature:paid_leave.requests)を持つ会社の /access/me。 */
    private const LEAVE_FEATURES = ['attendance', 'attendance.entry', 'attendance.timesheet', 'attendance.clock', 'paid_leave.requests'];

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

    public function test_balance_calls_the_contract_request_and_returns_the_backend_data_as_is(): void
    {
        $this->fakeAccess(features: self::LEAVE_FEATURES);
        $this->fakeBackendFromContract(self::CONTRACT);
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $result = $this->executeOne('get_my_leave_balance', []);

        $this->assertFalse($result['isError'] ?? false, json_encode($result));
        $this->assertSentMatchesContract(self::CONTRACT);

        // mcp側で合計を計算せず、backendの応答(data で包んだ形)をそのまま返す。合計は backend の値。
        $payload = json_decode($result['content'][0]['text'], true);
        $this->assertSame(ContractFixtures::response(self::CONTRACT)['body'], $payload);
        $this->assertSame(10, $payload['data']['paid']['total_remaining_days']);
        $this->assertSame('2028-06-30', $payload['data']['paid']['grants'][0]['expires_on']);
        $this->assertSame([], $payload['data']['special']);
        // 代休: 確定1日+仮付与1日(契約フィクスチャ)。合計は仮付与を含み、仮付与分を内訳で示す。
        $this->assertSame(2, $payload['data']['compensatory']['total_remaining_days']);
        $this->assertSame(0, $payload['data']['compensatory']['total_remaining_minutes']);
        $this->assertSame(1, $payload['data']['compensatory']['provisional_remaining_days']);
        $this->assertSame(0, $payload['data']['compensatory']['provisional_remaining_minutes']);
        $this->assertSame([false, true], array_column($payload['data']['compensatory']['grants'], 'is_provisional'));
        // 未充当(仮付与の休日出勤が未確定のため付与へ充当されていない代休)。合計は未充当を差し引いた値。
        $this->assertSame(0, $payload['data']['compensatory']['unallocated_days']);
        $this->assertSame(0, $payload['data']['compensatory']['unallocated_minutes']);
    }

    public function test_balance_does_not_call_the_old_paid_leave_balance_path(): void
    {
        $this->fakeAccess(features: self::LEAVE_FEATURES);
        $this->fakeBackendFromContract(self::CONTRACT);
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $this->executeOne('get_my_leave_balance', []);

        $this->assertTrue($this->wasSent('GET', '/leave/balance/mine'));
        $this->assertFalse($this->wasSent('GET', '/paid-leave/balance/mine'));
    }

    public function test_balance_is_refused_without_the_leave_scope_and_backend_is_not_called(): void
    {
        $this->fakeAccess(features: self::LEAVE_FEATURES);
        $this->fakeBackendFromContract(self::CONTRACT);
        $this->actingAsLinkedUser(['attendance:self:read']);

        $result = $this->executeOne('get_my_leave_balance', []);

        $this->assertTrue($result['isError'] ?? false, json_encode($result));
        $this->assertFalse($this->wasSent('GET', '/leave/balance/mine'));
    }

    public function test_balance_without_the_leave_feature_returns_a_notice_and_does_not_call_backend(): void
    {
        // 許可(token_scopes)は全部あるが、この会社には休暇の機能(paid_leave.requests)が無い。backendの403(ツールのエラー)を避けるため呼ばない。
        $this->fakeAccess(features: ['attendance', 'attendance.entry', 'attendance.timesheet', 'attendance.clock']);
        $this->fakeBackendFromContract(self::CONTRACT);
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $result = $this->executeOne('get_my_leave_balance', []);

        $this->assertFalse($result['isError'] ?? false, json_encode($result));
        $this->assertStringContainsString('この会社では休暇の残数を利用できません', $result['content'][0]['text']);
        $this->assertFalse($this->wasSent('GET', '/leave/balance/mine'));
    }

    public function test_search_finds_the_balance_tool_by_the_special_leave_and_remaining_keywords(): void
    {
        $this->fakeAccess();
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $response = $this->callTool('search_tools', ['query' => '特別休暇 残日数', 'limit' => 50])->assertOk();
        $result = json_decode(json_decode($response->getContent())->result->content[0]->text, true);

        $this->assertTrue($result['ok']);
        $this->assertContains('get_my_leave_balance', array_column($result['tools'], 'name'));
    }

    public function test_balance_tool_is_deferred_and_not_listed_directly(): void
    {
        $this->fakeAccess();
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $direct = array_column($this->rpc('tools/list')->json('result.tools'), 'name');

        $this->assertNotContains('get_my_leave_balance', $direct);
    }

    private function callTool(string $name, array $arguments = []): TestResponse
    {
        return $this->rpc('tools/call', ['name' => $name, 'arguments' => (object) $arguments]);
    }
}
