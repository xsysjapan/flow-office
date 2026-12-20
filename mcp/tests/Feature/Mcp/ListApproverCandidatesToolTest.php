<?php

namespace Tests\Feature\Mcp;

use App\Mcp\Tools\Approval\ListApproverCandidatesTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\FakesBackend;
use Tests\TestCase;

/**
 * list_approver_candidates ツール(薄いアダプタ)の認可・遅延ロード・出力。業務の流れは UseCases のテストで確かめる。
 */
class ListApproverCandidatesToolTest extends TestCase
{
    use FakesBackend, RefreshDatabase;

    private const APPROVER = '0190a1b2-0000-7000-8000-000000000007';

    private const SUBMIT_PATH = '*/attendance/months/2026-11/submit';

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

    private function searchUsersResponse(): void
    {
        $this->fakeAccess();
        $this->fakeBackend(['*/users/search*' => Http::response([
            'data' => [
                ['id' => self::APPROVER, 'name' => '田中 太郎', 'email' => 'tanaka@example.com', 'department' => '営業部', 'job_title' => '課長'],
                ['id' => '0190a1b2-0000-7000-8000-000000000008', 'name' => '佐藤 花子', 'email' => 'tanaka.hanako@example.com', 'department' => '経理部', 'job_title' => null],
            ],
            'meta' => ['total' => 2, 'per_page' => 20],
        ], 200)]);
    }

    public function test_is_not_listed_directly_but_is_found_by_search_tools(): void
    {
        $this->fakeAccess();
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $direct = array_column($this->rpc('tools/list')->json('result.tools'), 'name');
        $this->assertNotContains('list_approver_candidates', $direct);

        $search = $this->rpc('tools/call', ['name' => 'search_tools', 'arguments' => ['query' => '承認者', 'limit' => 10]]);
        $search->assertOk();
        $found = json_decode($this->rpcBody($search)['result']['content'][0]['text'], true)['tools'];
        $byName = array_column($found, null, 'name');

        $this->assertArrayHasKey('list_approver_candidates', $byName);
        $this->assertTrue($byName['list_approver_candidates']['annotations']['readOnlyHint']);
        $this->assertSame(['query'], $byName['list_approver_candidates']['inputSchema']['required']);
    }

    public function test_is_refused_without_the_approver_search_scope_and_does_not_call_backend(): void
    {
        $this->searchUsersResponse();
        $this->actingAsLinkedUser(['attendance:self:read', 'attendance:self:submit']);

        $result = $this->executeOne('list_approver_candidates', ['query' => '田中']);

        $this->assertTrue($result['isError']);
        $this->assertStringContainsString('not available', $result['content'][0]['text']);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/users/search'));
    }

    public function test_returns_candidates_with_the_approver_search_scope(): void
    {
        $this->searchUsersResponse();
        $this->actingAsLinkedUser(['approver:search']);

        $result = $this->executeOne('list_approver_candidates', ['query' => '田中']);

        $this->assertFalse($result['isError'] ?? false, json_encode($result));
        $payload = json_decode($result['content'][0]['text'], true);
        $this->assertSame([['id' => self::APPROVER, 'name' => '田中 太郎', 'department' => '営業部', 'job_title' => '課長']], $payload['candidates']);
        $this->assertSame(2, $payload['total_matched']);
        $this->assertFalse($payload['truncated']);
        $this->assertStringNotContainsString('example.com', $result['content'][0]['text']);
        Http::assertSent(function ($request) {
            if (! str_contains($request->url(), '/users/search')) {
                return false;
            }
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return $query === ['q' => '田中', 'permission' => 'approval.execute', 'matches_any_scope' => '1', 'per_page' => '20'];
        });
    }

    public function test_rejects_an_empty_or_too_long_query_before_calling_backend(): void
    {
        $this->searchUsersResponse();
        $this->actingAsLinkedUser(['approver:search']);

        $empty = $this->executeOne('list_approver_candidates', ['query' => '']);
        $this->assertTrue($empty['isError']);

        $tooLong = $this->executeOne('list_approver_candidates', ['query' => str_repeat('あ', 101)]);
        $this->assertTrue($tooLong['isError']);

        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/users/search'));
    }

    public function test_the_tool_is_read_only_and_idempotent(): void
    {
        $annotations = (new ListApproverCandidatesTool)->toArray()['annotations'];

        $this->assertTrue($annotations['readOnlyHint']);
        $this->assertTrue($annotations['idempotentHint']);
        $this->assertFalse($annotations['destructiveHint'] ?? false);
    }
}
