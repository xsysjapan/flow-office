<?php

namespace Tests\Feature\Mcp;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\FakesContractBackend;
use Tests\Support\ContractFixtures;
use Tests\TestCase;

/**
 * get_my_leave_balance(有給の残日数)が呼ぶbackendの GET /paid-leave/balance/mine の呼び方と応答の扱い。
 * 応答は backend の契約フィクスチャ(paid_leave_balance__limited_token)から作る(手書きの応答を使わない)。
 */
class LeaveBalanceToolTest extends TestCase
{
    use FakesContractBackend, RefreshDatabase;

    private const CONTRACT = 'paid_leave_balance__limited_token';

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
        $this->fakeAccess();
        $this->fakeBackendFromContract(self::CONTRACT);
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $result = $this->executeOne('get_my_leave_balance', []);

        $this->assertFalse($result['isError'] ?? false, json_encode($result));
        $this->assertSentMatchesContract(self::CONTRACT);

        // mcp側で合計を計算せず、backendの応答(data で包んだ形)をそのまま返す。total_remaining_days は backend の値。
        $payload = json_decode($result['content'][0]['text'], true);
        $this->assertSame(ContractFixtures::response(self::CONTRACT)['body'], $payload);
        $this->assertSame(10, $payload['data']['total_remaining_days']);
        $this->assertSame('2028-06-30', $payload['data']['grants'][0]['expires_on']);
    }

    public function test_balance_is_refused_without_the_leave_scope_and_backend_is_not_called(): void
    {
        $this->fakeAccess();
        $this->fakeBackendFromContract(self::CONTRACT);
        $this->actingAsLinkedUser(['attendance:self:read']);

        $result = $this->executeOne('get_my_leave_balance', []);

        $this->assertTrue($result['isError'] ?? false, json_encode($result));
        $this->assertFalse($this->wasSent('GET', '/paid-leave/balance/mine'));
    }

    public function test_search_finds_the_balance_tool_by_the_balance_keywords(): void
    {
        $this->fakeAccess();
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $response = $this->callTool('search_tools', ['query' => '有給 残日数', 'limit' => 50])->assertOk();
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
