<?php

namespace Tests\Feature\Mcp;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\FakesBackend;
use Tests\TestCase;

/**
 * T08(プロトコル版交渉・MCP-Protocol-Version・Origin)・T09(不正JSON・未知ツール・入力不正)。
 */
class ProtocolTest extends TestCase
{
    use FakesBackend, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeAccess();
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));
    }

    private function rpc(string $method, array $params = [], array $headers = [], int|string $id = 1): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/', ['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => (object) $params], $headers);
    }

    public function test_initialize_negotiates_the_protocol_version(): void
    {
        foreach (['2025-11-25', '2025-06-18', '2025-03-26'] as $version) {
            $this->rpc('initialize', ['protocolVersion' => $version, 'capabilities' => (object) [], 'clientInfo' => ['name' => 'c', 'version' => '1']])
                ->assertOk()
                ->assertJsonPath('result.protocolVersion', $version)
                ->assertJsonPath('result.serverInfo.name', 'flow-office-mcp')
                ->assertJsonStructure(['result' => ['capabilities', 'instructions']]);
        }

        // 未対応の版を要求されたら、サーバーが対応する版(最新のinitialize方式)を返す。
        $this->rpc('initialize', ['protocolVersion' => '2099-01-01', 'capabilities' => (object) []])
            ->assertOk()
            ->assertJsonPath('result.protocolVersion', '2025-11-25');
    }

    public function test_the_new_discovery_handshake_lists_supported_versions(): void
    {
        $this->rpc('server/discover', ['_meta' => [
            'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
            'io.modelcontextprotocol/clientCapabilities' => (object) [],
        ]], ['MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => 'server/discover'])
            ->assertOk()
            ->assertJsonPath('result.supportedVersions', ['2026-07-28']);
    }

    public function test_unsupported_mcp_protocol_version_header_is_rejected(): void
    {
        $this->rpc('tools/list', [], ['MCP-Protocol-Version' => '1999-01-01'])
            ->assertStatus(400)
            ->assertJsonPath('error.message', 'Unsupported protocol version');

        // 直接公開は業務ツール10個(頻用8+時刻指定の打刻の削除・承認)と search_tools・execute_tools。
        $this->rpc('tools/list', [], ['MCP-Protocol-Version' => '2025-06-18'])
            ->assertOk()
            ->assertJsonCount(12, 'result.tools');
    }

    public function test_requests_without_the_protocol_version_header_are_served(): void
    {
        $this->rpc('tools/list')->assertOk();
    }

    public function test_invalid_origin_is_rejected_with_403(): void
    {
        $this->rpc('tools/list', [], ['Origin' => 'https://evil.example'])
            ->assertStatus(403)
            ->assertJsonPath('error.message', 'Forbidden: The request origin is not allowed.');
    }

    public function test_allowed_origins_are_accepted(): void
    {
        config(['mcp.allowed_origins' => ['https://claude.ai']]);

        $this->rpc('tools/list', [], ['Origin' => 'https://claude.ai'])->assertOk();
        $this->rpc('tools/list', [], ['Origin' => config('app.url')])->assertOk();
        $this->rpc('tools/list', [], ['Origin' => 'http://localhost:3000'])->assertOk();
        $this->rpc('tools/list', [], ['Origin' => 'https://evil.example'])->assertStatus(403);
    }

    public function test_default_configuration_does_not_allow_any_origin(): void
    {
        $this->assertSame([], config('mcp.allowed_origins'));
        // MCP_REDIRECT_DOMAINS 未設定時の既定(主要AIサービスの4オリジン)。'*' は含まない
        $this->assertSame(
            ['https://claude.ai', 'https://claude.com', 'https://chatgpt.com', 'https://agent.meta.ai'],
            config('mcp.redirect_domains')
        );
        $this->assertNotContains('*', config('mcp.redirect_domains'));
    }

    public function test_notifications_get_no_body(): void
    {
        $response = $this->postJson('/', ['jsonrpc' => '2.0', 'method' => 'notifications/initialized']);

        $this->assertContains($response->getStatusCode(), [200, 202]);
        $this->assertSame('', trim((string) $response->getContent()));
    }

    public function test_invalid_json_is_a_parse_error(): void
    {
        $response = $this->call('POST', '/', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], '{not json');

        $response->assertJsonPath('error.code', -32700);
    }

    public function test_unknown_method_is_method_not_found(): void
    {
        $this->rpc('does/not/exist')->assertJsonPath('error.code', -32601);
    }

    public function test_unknown_tool_is_an_invalid_params_error(): void
    {
        $this->rpc('tools/call', ['name' => 'no_such_tool', 'arguments' => (object) []])
            ->assertJsonPath('error.code', -32602);
    }

    public function test_deferred_tools_cannot_be_called_directly(): void
    {
        $this->rpc('tools/call', ['name' => 'get_my_profile', 'arguments' => (object) []])
            ->assertJsonPath('error.code', -32602);
    }

    public function test_invalid_input_is_reported_as_a_tool_error_and_does_not_reach_backend(): void
    {
        $response = $this->rpc('tools/call', ['name' => 'get_my_attendance_day', 'arguments' => ['date' => 'not-a-date']]);

        $response->assertOk()->assertJsonPath('result.isError', true);
        $this->assertStringContainsString('date', (string) $response->json('result.content.0.text'));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/attendance/months'));
    }

    public function test_missing_required_input_is_a_tool_error(): void
    {
        $this->rpc('tools/call', ['name' => 'get_my_attendance_month', 'arguments' => (object) []])
            ->assertOk()
            ->assertJsonPath('result.isError', true);
    }

    public function test_the_server_identifies_itself_and_returns_a_tool_result(): void
    {
        $this->fakeBackend(['*/attendance/months/2026-07' => Http::response(['days' => [['work_date' => '2026-07-01', 'id' => 5]]], 200)]);

        $response = $this->rpc('tools/call', ['name' => 'get_my_attendance_day', 'arguments' => ['date' => '2026-07-01']]);

        $response->assertOk();
        $this->assertFalse((bool) $response->json('result.isError'));
        $this->assertSame(['work_date' => '2026-07-01', 'id' => 5], json_decode($response->json('result.content.0.text'), true));
    }
}
