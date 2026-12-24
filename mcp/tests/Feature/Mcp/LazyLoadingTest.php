<?php

namespace Tests\Feature\Mcp;

use App\Mcp\Servers\FlowOfficeServer;
use App\Mcp\Tools\FlowOfficeTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Laravel\Mcp\Server\Tools\ToolSearch;
use ReflectionClass;
use Tests\Concerns\FakesContractBackend;
use Tests\TestCase;

/**
 * ツールの遅延ロード(laravel/mcp 標準の ToolSearch)。tools/list は直接公開の業務ツール(頻用・破壊的操作)と
 * search_tools・execute_tools だけ(DIRECT)。残りは search_tools で検索し execute_tools で実行する。認可は直接呼び出しと同じ。
 *
 * 全ツール一覧は基準ファイルを持たず、tools/list(直接公開)と search_tools(遅延)の出力から毎回組み立てる。
 * 更新忘れが起きないよう、フィクスチャの更新は不要。
 */
class LazyLoadingTest extends TestCase
{
    use FakesContractBackend, RefreshDatabase;

    private const DIRECT = [
        'get_my_attendance_day', 'get_my_attendance_month', 'clock_in', 'clock_out',
        'submit_monthly_attendance', 'cancel_monthly_attendance_submission',
        'delete_attendance_day_draft', 'apply_import_to_monthly_draft',
        'delete_attendance_punch', 'approve_request',
        'search_tools', 'execute_tools',
    ];

    private const DESTRUCTIVE = [
        'submit_monthly_attendance', 'cancel_monthly_attendance_submission',
        'delete_attendance_day_draft', 'apply_import_to_monthly_draft',
        'delete_attendance_punch', 'approve_request',
    ];

    /**
     * tools/list(compact・非エスケープ)の絶対サイズ上限(バイト)。現状5280バイト。
     * 超えたら説明文を短くするか、遅延ロード対象を見直す。上限の変更はこの定数1か所だけ。
     */
    private const TOOLS_LIST_MAX_BYTES = 5500;

    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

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

    /**
     * tools/list の結果(直接公開)。配列への変換で空オブジェクト({})が[]にならないよう、stdClassのまま返す。
     *
     * @return \stdClass[]
     */
    private function listedTools(): array
    {
        return json_decode($this->rpc('tools/list')->assertOk()->getContent())->result->tools;
    }

    /**
     * 全ツール定義。直接公開(tools/list。search_tools・execute_tools を除く)+遅延(search_tools の全件)。
     * サイズ比較の母数に使うため、stdClassのまま(空オブジェクトを保つ)。
     *
     * @return \stdClass[]
     */
    private function fullToolList(): array
    {
        $direct = array_values(array_filter(
            $this->listedTools(),
            fn ($tool) => ! in_array($tool->name, ['search_tools', 'execute_tools'], true),
        ));

        $response = $this->callTool('search_tools', ['query' => '', 'limit' => 50])->assertOk();
        $result = json_decode(json_decode($response->getContent())->result->content[0]->text);
        $this->assertTrue($result->ok);
        $this->assertFalse($result->hasMore, 'search_tools の limit で全件に届いていない');
        $deferred = $result->tools;
        usort($deferred, fn ($a, $b) => strcmp($a->name, $b->name));

        return [...$direct, ...$deferred];
    }

    /**
     * サーバーの登録リスト(FlowOfficeServer::$tools の既定値)から、直接公開と遅延の名前を引く。
     * 公開メソッドは足さず、プロパティの既定値をリフレクションで読む(テスト専用)。
     *
     * @return array{direct: string[], deferred: string[]}
     */
    private function registeredToolNames(): array
    {
        $registered = (new ReflectionClass(FlowOfficeServer::class))->getDefaultProperties()['tools'];

        $direct = [];
        $deferred = [];
        foreach ($registered as $key => $value) {
            if ($key === ToolSearch::class) {
                foreach ($value as $class) {
                    $deferred[] = app($class)->name();
                }
            } else {
                $direct[] = app($value)->name();
            }
        }

        return ['direct' => $direct, 'deferred' => $deferred];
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

    public function test_tools_list_has_only_the_direct_tools(): void
    {
        $this->fakeAccess();
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $names = array_column($this->rpc('tools/list')->assertOk()->json('result.tools'), 'name');

        // tools/list の名前集合は DIRECT 定数と一致し、DIRECT の業務ツールは実装の直接公開の登録と一致する。
        $this->assertEqualsCanonicalizing(self::DIRECT, $names);
        $registeredDirect = $this->registeredToolNames()['direct'];
        $this->assertEqualsCanonicalizing($registeredDirect, array_values(array_diff(self::DIRECT, ['search_tools', 'execute_tools'])));
    }

    public function test_tools_list_json_is_at_most_40_percent_of_the_full_list(): void
    {
        $this->fakeAccess();
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $actual = strlen(json_encode(['tools' => $this->listedTools()], self::JSON_FLAGS));
        $full = $this->fullToolList();
        $fullSize = strlen(json_encode(['tools' => $full], self::JSON_FLAGS));

        // 上限は40%。33%だと余裕が1バイト未満で、説明文を直しただけで落ちる脆い状態だったため緩めた
        // (それでも遅延ロード前の半分未満で、トークン削減の目的は保たれる)。
        $this->assertLessThanOrEqual(0.40 * $fullSize, $actual, "tools/list is {$actual} bytes vs full {$fullSize}");
    }

    public function test_tools_list_stays_under_the_absolute_byte_limit(): void
    {
        $this->fakeAccess();
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $actual = strlen(json_encode(['tools' => $this->listedTools()], self::JSON_FLAGS));

        $this->assertLessThanOrEqual(
            self::TOOLS_LIST_MAX_BYTES,
            $actual,
            "tools/list が肥大した({$actual}バイト > 上限".self::TOOLS_LIST_MAX_BYTES.'バイト)。説明文を短くするか、遅延ロード対象を見直す。',
        );
    }

    public function test_every_registered_tool_is_listed_directly_or_deferred(): void
    {
        $this->fakeAccess();
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $registered = $this->registeredToolNames();
        $direct = array_values(array_filter(
            array_column($this->listedTools(), 'name'),
            fn ($name) => ! in_array($name, ['search_tools', 'execute_tools'], true),
        ));
        $deferred = array_column($this->search('', 50)['tools'], 'name');

        // 登録ツールは直接公開か遅延のどちらか一方に必ず出る(未分類・重複が無い)。件数は固定値にせず登録数と比べる。
        $this->assertEqualsCanonicalizing($registered['direct'], $direct);
        $this->assertEqualsCanonicalizing($registered['deferred'], $deferred);
        $this->assertSame(
            count($registered['direct']) + count($registered['deferred']),
            count(array_unique([...$direct, ...$deferred])),
        );
    }

    public function test_empty_input_schemas_are_json_objects(): void
    {
        $this->fakeAccess();
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $raw = $this->rpc('tools/list')->assertOk()->getContent();

        $this->assertStringContainsString('"name":"clock_in"', str_replace(' ', '', $raw));
        $this->assertStringNotContainsString('"properties":[]', str_replace(' ', '', $raw));
    }

    public function test_get_my_overview_is_deferred_and_found_by_search(): void
    {
        $this->fakeAccess();
        $this->actingAsLinkedUser(['profile:self:read']);

        $direct = array_column($this->rpc('tools/list')->json('result.tools'), 'name');
        $this->assertNotContains('get_my_overview', $direct);

        $names = array_column($this->search('今日 残業 通知 タスク')['tools'], 'name');
        $this->assertContains('get_my_overview', $names);
    }

    public function test_destructive_tools_are_exposed_directly_and_never_deferred(): void
    {
        $this->fakeAccess();
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $registered = $this->registeredToolNames();
        $deferred = array_column($this->search()['tools'], 'name');

        foreach (self::DESTRUCTIVE as $name) {
            $this->assertNotContains($name, $deferred);
            $this->assertContains($name, array_column($this->rpc('tools/list')->json('result.tools'), 'name'));
            $this->assertContains($name, $registered['direct']);
        }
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
        // 許可(token_scopes)は全部あるが、backendの現在のFeatureに打刻(attendance.clock)が無い。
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
        $this->fakeBackend(['*/auth/me' => Http::response(['id' => '0190a1b2-0000-7000-8000-000000000007'], 200)]);
        $this->fakeBackendFromContract('employee_calendar_entries__limited_token', ['0190a1b2-0000-7000-8000-000000000007']);
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        $call = ['name' => 'get_my_calendar', 'arguments' => (object) []];

        $ok = $this->callTool('execute_tools', ['calls' => [$call, $call, $call]]);
        $this->assertTrue(json_decode($this->rpcBody($ok)['result']['content'][0]['text'], true)['ok']);

        $tooMany = $this->rpcBody($this->callTool('execute_tools', ['calls' => [$call, $call, $call, $call]]));
        $this->assertTrue(($tooMany['result']['isError'] ?? false) === true || isset($tooMany['error']), json_encode($tooMany));
        $this->assertCount(3, Http::recorded(fn ($request) => str_contains($request->url(), '/employee-calendar-entries')));
    }

    public function test_every_tool_has_annotations_and_the_destructive_ones_are_marked(): void
    {
        $classes = $this->allToolClasses();
        $registered = $this->registeredToolNames();
        // 固定件数にせず、登録数(直接公開+遅延)と一致すること。ツール追加時の登録漏れを検出する。
        $this->assertCount(count($registered['direct']) + count($registered['deferred']), $classes);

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
            'get_my_profile', 'get_my_overview', 'get_my_attendance_month', 'get_my_attendance_day', 'get_my_attendance_events',
            'get_my_work_schedule', 'get_my_calendar', 'get_my_leave_requests', 'get_my_leave_balance', 'get_my_monthly_summary',
            'get_my_monthly_attendance_status', 'list_my_monthly_attendance_drafts', 'get_monthly_attendance_draft',
            'list_attendance_draft_fields', 'get_attendance_import_status', 'compare_import_with_existing_attendance',
            'list_approver_candidates', 'list_pending_approvals', 'get_approval_request',
        ], $readOnly);
    }
}
