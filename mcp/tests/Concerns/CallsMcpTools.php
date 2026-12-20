<?php

namespace Tests\Concerns;

use App\Models\McpUser;
use App\Models\MonthlyAttendanceDraft;
use App\Models\MonthlyDraftStatus;
use Illuminate\Testing\TestResponse;

/**
 * 台本テスト(tests/Scenario)用。AIクライアントと同じ経路(JSON-RPCの tools/list・search_tools・
 * 直接公開ツールの tools/call・遅延ロードのツールの execute_tools)でMCPを呼ぶ。
 * 結果は {isError: bool, text: string}(利用者に見える本文)で返す。
 */
trait CallsMcpTools
{
    protected function rpc(string $method, array $params = []): TestResponse
    {
        return $this->postJson('/', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object) $params]);
    }

    /** @return list<string> tools/list(直接公開のツール名) */
    protected function directToolNames(): array
    {
        return array_column($this->rpc('tools/list')->assertOk()->json('result.tools'), 'name');
    }

    /** @return list<array<string, mixed>> search_tools で見つかったツール(遅延ロードを含む) */
    protected function searchTools(string $query): array
    {
        $response = $this->rpc('tools/call', ['name' => 'search_tools', 'arguments' => ['query' => $query, 'limit' => 50]])->assertOk();

        return json_decode($this->rpcBody($response)['result']['content'][0]['text'], true)['tools'];
    }

    /** @return array{isError: bool, text: string} 直接公開のツール(tools/call) */
    protected function callDirect(string $name, array $arguments = []): array
    {
        $result = $this->rpcBody($this->rpc('tools/call', ['name' => $name, 'arguments' => (object) $arguments])->assertOk())['result'];

        return ['isError' => (bool) ($result['isError'] ?? false), 'text' => (string) $result['content'][0]['text']];
    }

    /** @return array{isError: bool, text: string} 遅延ロードのツール(execute_tools 経由) */
    protected function executeDeferred(string $name, array $arguments = []): array
    {
        $result = $this->rpcBody($this->rpc('tools/call', [
            'name' => 'execute_tools',
            'arguments' => ['calls' => [['name' => $name, 'arguments' => (object) $arguments]]],
        ])->assertOk())['result'];

        $inner = json_decode((string) $result['content'][0]['text'], true)['results'][0];

        return ['isError' => (bool) ($inner['isError'] ?? false), 'text' => (string) $inner['content'][0]['text']];
    }

    /** @return array<string, mixed> 成功した応答の本文(JSON) */
    protected function decodeOk(array $result): array
    {
        $this->assertFalse($result['isError'], $result['text']);

        return json_decode($result['text'], true, 512, JSON_THROW_ON_ERROR);
    }

    protected function createDraft(McpUser $user, string $status = MonthlyDraftStatus::READY_TO_SUBMIT, string $targetMonth = '2026-11'): MonthlyAttendanceDraft
    {
        return MonthlyAttendanceDraft::query()->create([
            'user_id' => $user->getKey(),
            'target_month' => $targetMonth,
            'status' => $status,
            'created_by_user_id' => $user->getKey(),
        ]);
    }
}
