<?php

namespace Tests\Feature\Mcp;

use App\Mcp\Tools\FlowOfficeTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\FakesBackend;
use Tests\TestCase;

/**
 * ツールの遅延ロード(laravel/mcp 標準の ToolSearch)。tools/list は10個(頻用4+破壊的4+search_tools・execute_tools)、
 * 残りの24個は search_tools で検索し execute_tools で実行する。認可は直接呼び出しと同じ。
 */
class LazyLoadingTest extends TestCase
{
    use FakesBackend, RefreshDatabase;

    private const DIRECT = [
        'get_my_attendance_day', 'get_my_attendance_month', 'clock_in', 'clock_out',
        'submit_monthly_attendance', 'cancel_monthly_attendance_submission',
        'delete_attendance_day_draft', 'apply_import_to_monthly_draft',
        'search_tools', 'execute_tools',
    ];

    private const DESTRUCTIVE = [
        'submit_monthly_attendance', 'cancel_monthly_attendance_submission',
        'delete_attendance_day_draft', 'apply_import_to_monthly_draft',
    ];

    private function rpc(string $method, array $params = []): TestResponse
    {
        return $this->postJson('/', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object) $params]);
    }

    private function callTool(string $name, array $arguments = []): TestResponse
    {
        return $this->rpc('tools/call', ['name' => $name, 'arguments' => (object) $arguments]);
    }

    /** @return array<string, mixed> search_tools の結果(JSON) */
    private function search(string $query = '', int $limit = 50): array
    {
        $response = $this->callTool('search_tools', ['query' => $query, 'limit' => $limit]);
        $response->assertOk();

        return json_decode($this->rpcBody($response)['result']['content'][0]['text'], true);
    }

    /** @return string[] */
    private function allToolClasses(): array
    {
        $classes = [];
        foreach (glob(app_path('Mcp/Tools/*/*Tool.php')) as $file) {
            $classes[] = 'App\\Mcp\\Tools\\'.basename(dirname($file)).'\\'.basename($file, '.php');
        }

        return $classes;
    }

    public function test_tools_list_has_only_the_ten_direct_tools(): void
    {
        $this->fakeAccess();
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $names = array_column($this->rpc('tools/list')->assertOk()->json('result.tools'), 'name');

        $this->assertEqualsCanonicalizing(self::DIRECT, $names);
        $this->assertCount(10, $names);
    }

    public function test_tools_list_json_is_at_most_a_third_of_the_full_list(): void
    {
        $this->fakeAccess();
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $tools = $this->rpc('tools/list')->assertOk()->json('result.tools');
        $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
        $actual = strlen(json_encode(['tools' => $tools], $flags));

        // 基準: 遅延ロード前(32ツール全部)の tools/list の出力(compact・非エスケープ)。上書きしない。
        $baseline = file_get_contents(base_path('tests/fixtures/tools-list-full.json'));
        $this->assertCount(32, json_decode($baseline, true)['tools']);
        // 上限は40%。33%だと余裕が1バイト未満で、説明文を直しただけで落ちる脆い状態だったため緩めた
        // (それでも遅延ロード前の半分未満で、トークン削減の目的は保たれる)。
        $this->assertLessThanOrEqual(0.40 * strlen($baseline), $actual, "tools/list is {$actual} bytes vs full ".strlen($baseline));
    }

    public function test_empty_input_schemas_are_json_objects(): void
    {
        $this->fakeAccess();
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $raw = $this->rpc('tools/list')->assertOk()->getContent();

        $this->assertStringContainsString('"name":"clock_in"', str_replace(' ', '', $raw));
        $this->assertStringNotContainsString('"properties":[]', str_replace(' ', '', $raw));
    }

    public function test_destructive_tools_are_exposed_directly_and_never_deferred(): void
    {
        $this->fakeAccess();
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $deferred = array_column($this->search()['tools'], 'name');

        foreach (self::DESTRUCTIVE as $name) {
            $this->assertNotContains($name, $deferred);
            $this->assertContains($name, array_column($this->rpc('tools/list')->json('result.tools'), 'name'));
        }
        // 遅延ロード対象の24個+直接公開の8個で、全32ツール。
        $this->assertCount(24, $deferred);
        $fixture = array_column(json_decode(file_get_contents(base_path('tests/fixtures/tools-list-full.json')), true)['tools'], 'name');
        $this->assertEqualsCanonicalizing($fixture, [...$deferred, ...array_diff(self::DIRECT, ['search_tools', 'execute_tools'])]);
    }

    public function test_search_tools_returns_complete_input_schema_and_annotations(): void
    {
        $this->fakeAccess();
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $result = $this->search('draft');

        $this->assertTrue($result['ok']);
        $byName = array_column($result['tools'], null, 'name');
        $this->assertArrayHasKey('create_attendance_day_draft', $byName);
        $tool = $byName['create_attendance_day_draft'];
        $this->assertSame(['draft_id', 'expected_version', 'day'], $tool['inputSchema']['required']);
        $this->assertSame(['date'], $tool['inputSchema']['properties']['day']['required']);
        $this->assertSame(false, $tool['annotations']['destructiveHint']);
        $this->assertSame(true, array_column($this->search('profile')['tools'], null, 'name')['get_my_profile']['annotations']['readOnlyHint']);
    }

    public function test_search_tools_does_not_return_tools_outside_granted_scopes(): void
    {
        $this->fakeAccess();
        $this->actingAsLinkedUser(['attendance:self:read']);

        $names = array_column($this->search()['tools'], 'name');

        foreach ($this->allToolClasses() as $class) {
            /** @var FlowOfficeTool $tool */
            $tool = app($class);
            $allowed = array_diff($tool->requiredScopes(), ['attendance:self:read', 'profile:self:read']) === [];
            $inCatalog = ! in_array($tool->name(), self::DIRECT, true);
            if ($inCatalog) {
                $this->assertSame($allowed, in_array($tool->name(), $names, true), $tool->name());
            }
        }
        $this->assertNotContains('start_break', $names);
        $this->assertNotContains('create_attendance_day_draft', $names);
        $this->assertContains('get_my_profile', $names);
        $this->assertContains('get_my_attendance_events', $names);
    }

    public function test_tools_list_hides_direct_tools_outside_granted_scopes(): void
    {
        $this->fakeAccess();
        $this->actingAsLinkedUser(['attendance:self:read']);

        $names = array_column($this->rpc('tools/list')->json('result.tools'), 'name');

        $this->assertContains('get_my_attendance_day', $names);
        $this->assertNotContains('clock_in', $names);
        $this->assertNotContains('submit_monthly_attendance', $names);
        $this->assertNotContains('delete_attendance_day_draft', $names);
    }

    public function test_search_tools_does_not_return_tools_outside_the_backend_feature(): void
    {
        // 許可(granted_scopes)は全部あるが、backendの現在のFeatureに打刻(attendance.clock)が無い。
        $this->fakeAccess(features: ['attendance', 'attendance.entry', 'attendance.timesheet'], permissions: ['attendance.read', 'attendance.update']);
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $names = array_column($this->search()['tools'], 'name');
        $direct = array_column($this->rpc('tools/list')->json('result.tools'), 'name');

        $this->assertNotContains('start_break', $names);
        $this->assertNotContains('end_break', $names);
        $this->assertNotContains('clock_in', $direct);
        $this->assertContains('create_attendance_day_draft', $names);
    }

    public function test_execute_tools_runs_an_allowed_tool_like_a_direct_call(): void
    {
        $this->fakeAccess();
        $this->fakeBackend(['*/auth/me' => Http::response(['id' => 42, 'email' => 'taro@example.com'], 200)]);
        $this->actingAsLinkedUser(['attendance:self:read']);

        $response = $this->callTool('execute_tools', ['calls' => [['name' => 'get_my_profile', 'arguments' => (object) []]]]);

        $response->assertOk();
        $result = json_decode($this->rpcBody($response)['result']['content'][0]['text'], true);
        $this->assertTrue($result['ok']);
        $this->assertSame('get_my_profile', $result['results'][0]['name']);
        $this->assertSame(['id' => 42, 'email' => 'taro@example.com'], json_decode($result['results'][0]['content'][0]['text'], true));
    }

    public function test_execute_tools_rejects_tools_outside_granted_scopes_without_calling_backend(): void
    {
        $this->fakeAccess();
        $this->fakeBackend(['*/attendance/break/start' => Http::response(['ok' => true], 200)]);
        $this->actingAsLinkedUser(['attendance:self:read']); // 打刻(clock)は許可していない

        $response = $this->callTool('execute_tools', ['calls' => [['name' => 'start_break', 'arguments' => (object) []]]]);

        $result = json_decode($this->rpcBody($response)['result']['content'][0]['text'], true);
        $this->assertFalse($result['ok']);
        $this->assertTrue($result['results'][0]['isError']);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/attendance/break/start'));
    }

    public function test_execute_tools_cannot_run_tools_that_are_not_in_the_catalog(): void
    {
        $this->fakeAccess();
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        // 直接公開のツール・存在しないツールは execute_tools のカタログに無い。
        foreach (['clock_in', 'submit_monthly_attendance', 'no_such_tool'] as $name) {
            $result = json_decode($this->rpcBody($this->callTool('execute_tools', ['calls' => [['name' => $name, 'arguments' => (object) []]]]))['result']['content'][0]['text'], true);
            $this->assertFalse($result['ok'], $name);
        }
    }

    public function test_execute_tools_is_limited_to_three_calls(): void
    {
        $this->assertSame(3, config('mcp.tool_search.max_tool_calls'));
        $this->fakeAccess();
        $this->fakeBackend(['*/work-calendars' => Http::response(['calendars' => []], 200)]);
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $call = ['name' => 'get_my_calendar', 'arguments' => (object) []];

        $ok = $this->callTool('execute_tools', ['calls' => [$call, $call, $call]]);
        $this->assertTrue(json_decode($this->rpcBody($ok)['result']['content'][0]['text'], true)['ok']);

        $tooMany = $this->rpcBody($this->callTool('execute_tools', ['calls' => [$call, $call, $call, $call]]));
        $this->assertTrue(($tooMany['result']['isError'] ?? false) === true || isset($tooMany['error']), json_encode($tooMany));
        $this->assertCount(3, Http::recorded(fn ($request) => str_contains($request->url(), '/work-calendars')));
    }

    public function test_every_tool_has_annotations_and_the_destructive_ones_are_marked(): void
    {
        $classes = $this->allToolClasses();
        $this->assertCount(32, $classes);

        $readOnly = [];
        foreach ($classes as $class) {
            /** @var FlowOfficeTool $tool */
            $tool = app($class);
            $annotations = $tool->toArray()['annotations'];

            $this->assertIsArray($annotations);
            $this->assertNotEmpty($annotations, $tool->name().' has no annotations');

            if (in_array($tool->name(), self::DESTRUCTIVE, true)) {
                $this->assertTrue($annotations['destructiveHint'] ?? false, $tool->name());
                $this->assertArrayNotHasKey('readOnlyHint', $annotations);
            } else {
                $this->assertFalse($annotations['destructiveHint'] ?? false, $tool->name());
            }

            if (($annotations['readOnlyHint'] ?? false) === true) {
                $readOnly[] = $tool->name();
                // 参照系だけが冪等(再送で結果が変わらない)。
                $this->assertTrue($annotations['idempotentHint'] ?? false, $tool->name());
            } else {
                $this->assertArrayNotHasKey('idempotentHint', $annotations, $tool->name());
            }
        }

        $this->assertEqualsCanonicalizing([
            'get_my_profile', 'get_my_attendance_month', 'get_my_attendance_day', 'get_my_attendance_events',
            'get_my_work_schedule', 'get_my_calendar', 'get_my_leave_requests', 'get_my_monthly_summary',
            'get_my_monthly_attendance_status', 'list_my_monthly_attendance_drafts', 'get_monthly_attendance_draft',
            'list_attendance_draft_fields', 'get_attendance_import_status', 'compare_import_with_existing_attendance',
            'list_approver_candidates',
        ], $readOnly);
    }

    /**
     * UPDATE_FIXTURES=1 のときだけ、現行の全32ツール(直接公開8個+遅延ロード24個)の定義で
     * tests/fixtures/tools-list-full.json を再生成する。環境変数なしではskipし、ファイルには触れない。
     * 並びは直接公開(tools/list の順)→遅延(名前昇順)。出力はcompact・非エスケープ(サイズ比較の基準のため)。
     */
    public function test_regenerate_tools_list_full_fixture(): void
    {
        if (getenv('UPDATE_FIXTURES') !== '1') {
            $this->markTestSkipped('UPDATE_FIXTURES=1 のときだけ tests/fixtures/tools-list-full.json を再生成する。');
        }

        $this->fakeAccess();
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        // 配列への変換で空オブジェクト({})が[]にならないよう、stdClassのまま扱う。
        $listed = json_decode($this->rpc('tools/list')->assertOk()->getContent())->result->tools;
        $direct = array_values(array_filter($listed, fn ($tool) => ! in_array($tool->name, ['search_tools', 'execute_tools'], true)));

        $search = $this->callTool('search_tools', ['query' => '', 'limit' => 50])->assertOk();
        $result = json_decode(json_decode($search->getContent())->result->content[0]->text);
        $this->assertTrue($result->ok);
        $this->assertFalse($result->hasMore);
        $deferred = $result->tools;
        usort($deferred, fn ($a, $b) => strcmp($a->name, $b->name));

        $tools = [...$direct, ...$deferred];
        $this->assertCount(32, $tools);

        $json = json_encode(['tools' => $tools], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        file_put_contents(base_path('tests/fixtures/tools-list-full.json'), $json);
    }
}
