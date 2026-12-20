<?php

namespace Tests\Feature\Mcp;

use App\Mcp\Tools\FlowOfficeTool;
use App\Models\McpAuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\FakesContractBackend;
use Tests\TestCase;

/**
 * ツール実行時の認可(承認ページで許可したスコープ・backendの現在のFeature/Permission)、
 * クライアントごとの分離、監査ログ、読み取りツールがbackendに書き込まないこと(T10)。
 */
class ToolAuthorizationTest extends TestCase
{
    use FakesContractBackend, RefreshDatabase;

    private function rpc(string $name, array $arguments = [], array $headers = []): \Illuminate\Testing\TestResponse
    {
        app()->forgetScopedInstances();

        return $this->withHeaders($headers)->postJson('/', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => (object) $arguments]]);
    }

    public function test_two_clients_of_one_user_use_their_own_backend_token_and_token_scopes(): void
    {
        // /access/me の token_scopes は連携トークンごとに異なる(クライアントAは打刻可、Bは参照のみ)。
        $scopesByToken = [
            'Bearer token-a' => ['attendance:self:clock', 'profile:self:read'],
            'Bearer token-b' => ['attendance:self:read', 'profile:self:read'],
        ];
        $this->fakeBackend(['*/access/me' => fn (Request $request) => Http::response([
            'features' => ['attendance', 'attendance.entry', 'attendance.timesheet', 'attendance.clock'],
            'permissions' => ['attendance.read', 'attendance.update'],
            'token_scopes' => $scopesByToken[$request->header('Authorization')[0]],
        ], 200)]);
        $this->fakeBackend(['*/attendance/clock-in' => Http::response(['id' => 1], 201)]);
        $a = $this->createClient(['https://a.example/cb'], 'A');
        $b = $this->createClient(['https://b.example/cb'], 'B');

        $this->actingAsLinkedUser(['attendance:self:clock'], $a, backendToken: 'token-a');
        $this->actingAsLinkedUser(['attendance:self:read'], $b, backendToken: 'token-b');

        // B は打刻を許可していない: ツールとして見えず、実行できない。backendにも届かない。
        $this->rpc('clock_in')->assertJsonPath('error.code', -32602);
        $this->assertCount(0, $this->backendRequests('POST'));

        // A は打刻でき、A自身のbackendトークンで呼ばれる。
        $this->actingAsLinkedUser(['attendance:self:clock'], $a, backendToken: 'token-a');
        $this->rpc('clock_in')->assertJsonPath('result.isError', false);
        $post = $this->backendRequests('POST')->first()[0];
        $this->assertTrue($post->hasHeader('Authorization', 'Bearer token-a'));
    }

    public function test_runtime_recheck_of_backend_feature_hides_and_blocks_the_tool(): void
    {
        // 許可済みスコープでも、backendの現在のFeatureに打刻が無ければ実行しない。
        $this->fakeAccess(features: ['attendance', 'attendance.entry'], permissions: ['attendance.read', 'attendance.update']);
        $this->fakeBackend(['*/attendance/clock-in' => Http::response(['id' => 1], 201)]);
        $this->actingAsLinkedUser(['attendance:self:clock']);

        $response = $this->rpc('clock_in');

        $this->assertTrue($response->json('result.isError') === true || $response->json('error') !== null);
        $this->assertCount(0, $this->backendRequests('POST'));
        // 一覧にも出ない(search_toolsでも見つからない)。
        $names = array_column($this->postJson('/', ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'])->json('result.tools'), 'name');
        $this->assertNotContains('clock_in', $names);
    }

    public function test_audit_log_records_real_tool_name_result_and_protocol_version_without_input(): void
    {
        $this->fakeAccess();
        $this->fakeBackend([
            '*/attendance/clock-in' => Http::response(['id' => 1], 201),
            '*/auth/me' => Http::response(['id' => 1, 'email' => 'taro@example.com'], 200),
        ]);
        $client = $this->createClient();
        $user = $this->actingAsLinkedUser(['attendance:self:clock', 'attendance:self:read'], $client);

        $this->rpc('clock_in', [], ['MCP-Protocol-Version' => '2025-06-18'])->assertOk();
        // 遅延ロードのツールは execute_tools 経由でも実名で記録される。
        $this->rpc('execute_tools', ['calls' => [['name' => 'get_my_profile', 'arguments' => (object) []]]])->assertOk();
        // 入力不正
        $this->rpc('get_my_attendance_day', ['date' => 'SECRET-REASON-XYZ']);

        $rows = McpAuditLog::query()->orderBy('id')->get();
        $this->assertSame(['clock_in', 'get_my_profile', 'get_my_attendance_day'], $rows->pluck('tool_name')->all());
        $this->assertSame([McpAuditLog::RESULT_SUCCESS, McpAuditLog::RESULT_SUCCESS, McpAuditLog::RESULT_INVALID_INPUT], $rows->pluck('result')->all());
        $this->assertSame('2025-06-18', $rows[0]->protocol_version);
        $this->assertSame($user->getKey(), $rows[0]->mcp_user_id);
        $this->assertSame((string) $client->getKey(), $rows[0]->client_id);
        $this->assertNotEmpty($rows[0]->request_id);
        $this->assertStringNotContainsString('SECRET-REASON-XYZ', json_encode($rows->toArray()));
        $this->assertStringNotContainsString('token', strtolower(json_encode($rows->makeVisible([])->toArray())));
    }

    public function test_backend_error_is_audited_as_backend_error(): void
    {
        $this->fakeAccess();
        $this->fakeBackend(['*/attendance/clock-in' => Http::response(['message' => 'boom'], 500)]);
        $this->actingAsLinkedUser(['attendance:self:clock']);

        $this->rpc('clock_in')->assertJsonPath('result.isError', true);

        $this->assertSame(McpAuditLog::RESULT_BACKEND_ERROR, McpAuditLog::query()->where('tool_name', 'clock_in')->value('result'));
    }

    /** T10: 読み取りツール(IsReadOnly)はbackendのGETしか呼ばない。 */
    public function test_read_only_tools_never_call_backend_write_apis(): void
    {
        $readOnly = [];
        foreach (glob(app_path('Mcp/Tools/*/*Tool.php')) as $file) {
            $class = 'App\\Mcp\\Tools\\'.basename(dirname($file)).'\\'.basename($file, '.php');
            $ref = new \ReflectionClass($class);
            if ($ref->getAttributes(\Laravel\Mcp\Server\Tools\Annotations\IsReadOnly::class) === []) {
                continue;
            }
            $readOnly[] = $class;
            $source = (string) file_get_contents($file);
            // 書き込み系のBackendApiClientメソッド(post/put/delete)を使っていない。
            $this->assertDoesNotMatchRegularExpression('/->(post|put|delete|patch)\(/', $source, $class);
        }
        $this->assertGreaterThanOrEqual(14, count($readOnly));

        // 実行でも確認: 代表的な読み取りツールを実際に呼ぶ。
        $this->fakeAccess();
        $this->fakeBackend([
            '*/auth/me' => Http::response(['id' => 1], 200),
            '*/attendance/*' => Http::response(['days' => []], 200),
        ]);
        $this->fakeBackendFromContract('employee_calendar_entries__limited_token', ['0190a1b2-0000-7000-8000-000000000007']);
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));
        $this->rpc('get_my_attendance_day', ['date' => '2026-07-01']);
        $this->rpc('get_my_attendance_month', ['month' => '2026-07']);
        $this->rpc('execute_tools', ['calls' => [
            ['name' => 'get_my_profile', 'arguments' => (object) []],
            ['name' => 'get_my_calendar', 'arguments' => (object) []],
        ]]);

        $this->assertGreaterThan(0, $this->backendRequests('GET')->count());
        $this->assertCount(0, $this->backendRequests('POST'));
        $this->assertCount(0, $this->backendRequests('PUT'));
        $this->assertCount(0, $this->backendRequests('DELETE'));
    }

    public function test_every_tool_declares_required_scopes_that_exist_in_the_scope_catalog(): void
    {
        foreach (glob(app_path('Mcp/Tools/*/*Tool.php')) as $file) {
            $class = 'App\\Mcp\\Tools\\'.basename(dirname($file)).'\\'.basename($file, '.php');
            if (! is_subclass_of($class, FlowOfficeTool::class)) {
                continue;
            }
            $scopes = app($class)->requiredScopes();
            $this->assertNotEmpty($scopes, $class);
            foreach ($scopes as $scope) {
                $this->assertArrayHasKey($scope, config('mcp.scopes'), $class);
            }
        }
    }
}
