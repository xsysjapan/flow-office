<?php

namespace Tests\Feature\Mcp;

use App\Mcp\Support\BackendSession;
use App\Mcp\Tools\Profile\GetMyProfileTool;
use App\Models\McpUserBackendToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Laravel\Mcp\Request;
use Tests\Concerns\FakesBackend;
use Tests\TestCase;

/**
 * ツールの公開・実行の許可を、backendの連携トークンのability(`/access/me` の `token_scopes`)で決める。
 * 縮小・拡大は次のリクエストから反映され、縮小しても連携は失効しない(縮小した許可範囲のツールは一覧・実行から外すだけで、backendを呼ばないため)。
 */
class TokenScopesTest extends TestCase
{
    use FakesBackend, RefreshDatabase;

    private const READ_PROFILE = ['attendance:self:read', 'profile:self:read'];

    private function rpc(string $method, array $params = []): \Illuminate\Testing\TestResponse
    {
        app()->forgetScopedInstances();

        return $this->postJson('/', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object) $params]);
    }

    /** @return string[] 直接公開のツール名 */
    private function toolNames(): array
    {
        return array_column($this->rpc('tools/list')->json('result.tools') ?? [], 'name');
    }

    public function test_tools_list_shows_only_the_tools_allowed_by_token_scopes(): void
    {
        $this->actingAsLinkedUser(['attendance:self:read']);
        $this->fakeAccess(tokenScopes: self::READ_PROFILE);

        $names = $this->toolNames();

        $this->assertContains('get_my_attendance_day', $names);
        $this->assertNotContains('clock_in', $names);
        $this->assertNotContains('submit_monthly_attendance', $names);
    }

    public function test_shrinking_token_scopes_hides_the_tool_and_keeps_the_link(): void
    {
        $this->actingAsLinkedUser(['attendance:self:clock']);
        $this->fakeAccess(tokenScopes: ['attendance:self:clock', 'attendance:self:read', 'profile:self:read']);
        $this->fakeBackend([
            '*/attendance/clock-in' => Http::response(['id' => 1], 201),
            '*/attendance/months/*' => Http::response(['days' => []], 200),
        ]);
        $this->assertContains('clock_in', $this->toolNames());

        // backendで打刻を外した(縮小)。
        $this->fakeAccess(tokenScopes: self::READ_PROFILE);

        $this->assertNotContains('clock_in', $this->toolNames());
        $this->rpc('tools/call', ['name' => 'clock_in', 'arguments' => (object) []])->assertJsonPath('error.code', -32602);
        Http::assertNotSent(fn (HttpRequest $request) => str_contains($request->url(), '/attendance/clock-in'));

        // 連携は失効していない(保存トークンが残り、許可された読み取りは続けて使える)。
        $this->assertSame(1, McpUserBackendToken::query()->count());
        $read = $this->rpc('tools/call', ['name' => 'get_my_attendance_month', 'arguments' => ['year_month' => '2026-07']]);
        $read->assertOk();
        $read->assertJsonPath('result.isError', false);
    }

    public function test_expanding_token_scopes_shows_the_tool(): void
    {
        $this->actingAsLinkedUser(['attendance:self:read']);
        $this->fakeAccess(tokenScopes: self::READ_PROFILE);
        $this->assertNotContains('clock_in', $this->toolNames());

        // backendで打刻を追加した(拡大)。次のリクエストから見える。
        $this->fakeAccess(tokenScopes: ['attendance:self:clock', 'attendance:self:read', 'profile:self:read']);

        $this->assertContains('clock_in', $this->toolNames());
    }

    public function test_token_scopes_alone_do_not_allow_a_tool_the_backend_feature_does_not_allow(): void
    {
        // 許可(token_scopes)に打刻はあるが、backendの現在のFeatureに打刻(attendance.clock)が無い。
        $this->actingAsLinkedUser(['attendance:self:clock']);
        $this->fakeAccess(features: ['attendance', 'attendance.entry', 'attendance.timesheet'], tokenScopes: ['attendance:self:clock', 'profile:self:read']);

        $this->assertNotContains('clock_in', $this->toolNames());
    }

    public function test_missing_token_scopes_key_shows_no_tools(): void
    {
        $this->actingAsLinkedUser(['attendance:self:read']);
        $this->fakeBackend(['*/access/me' => Http::response([
            'features' => ['attendance', 'attendance.entry', 'attendance.timesheet', 'attendance.clock'],
            'permissions' => ['attendance.read', 'attendance.update'],
        ], 200)]);

        $names = $this->toolNames();

        $this->assertNotContains('get_my_profile', $names);
        $this->assertNotContains('get_my_attendance_day', $names);
        $this->assertNotContains('clock_in', $names);
        $this->assertSame(1, McpUserBackendToken::query()->count());
    }

    public function test_star_token_scopes_show_no_tools(): void
    {
        $this->actingAsLinkedUser(['attendance:self:read']);
        $this->fakeAccess(tokenScopes: ['*']);

        $names = $this->toolNames();

        $this->assertNotContains('get_my_profile', $names);
        $this->assertNotContains('get_my_attendance_day', $names);
        $this->assertNotContains('clock_in', $names);
    }

    public function test_failed_access_check_shows_no_tools_and_does_not_revoke_the_link(): void
    {
        $this->actingAsLinkedUser(['attendance:self:read']);
        $this->fakeBackend(['*/access/me' => Http::response(['message' => 'boom'], 500)]);

        $names = $this->toolNames();

        $this->assertNotContains('get_my_profile', $names);
        $this->assertNotContains('get_my_attendance_day', $names);
        $this->assertSame(1, McpUserBackendToken::query()->count());
    }

    public function test_runtime_check_refuses_a_tool_when_token_scopes_are_unavailable(): void
    {
        // 一覧の判定を経ず、ツールを直接実行した場合(同じリクエスト内で再確認される)も、許可を確認できないと実行しない。
        $this->actingAsLinkedUser(['profile:self:read']);
        $this->fakeBackend(['*/access/me' => Http::response(['features' => [], 'permissions' => []], 200)]);
        $this->fakeBackend(['*/auth/me' => Http::response(['id' => 1], 200)]);

        app()->forgetScopedInstances();
        $response = app(GetMyProfileTool::class)->handle(new Request([]), app(BackendSession::class));

        $this->assertTrue($response->isError());
        $this->assertStringContainsString('一時的に確認できません', $response->content()->toArray()['text']);
        Http::assertNotSent(fn (HttpRequest $request) => str_contains($request->url(), '/auth/me'));
    }
}
