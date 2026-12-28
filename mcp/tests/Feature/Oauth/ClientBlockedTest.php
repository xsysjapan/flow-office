<?php

namespace Tests\Feature\Oauth;

use App\Mcp\Support\BackendLinkStoppedException;
use App\Mcp\Support\BackendSession;
use App\Mcp\Tools\Clock\ClockInTool;
use App\Models\McpAuditLog;
use App\Models\McpUserBackendToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Laravel\Mcp\Request;
use Laravel\Passport\Client;
use Laravel\Passport\Passport;
use Tests\Concerns\DrivesOAuthFlow;
use Tests\TestCase;

/**
 * OAuth2クライアントのブロック(backendの403 error_code=client_blocked)。連携の無効化(integration_disabled)と
 * 同じ扱いにする: 失効しない・一覧にはツールを出す・呼び出しは専用の文言で止める・リフレッシュは通す。
 * backendの応答は Http::fake の流儀でモックする(契約フィクスチャは使わない)。
 */
class ClientBlockedTest extends TestCase
{
    use DrivesOAuthFlow, RefreshDatabase;

    private const SCOPES = ['attendance:self:read', 'attendance:self:clock'];

    private const ACCESS_OK = ['features' => ['attendance.clock', 'attendance.entry', 'attendance.timesheet'], 'permissions' => ['attendance.read', 'attendance.update'], 'token_scopes' => ['attendance:self:clock', 'attendance:self:read', 'profile:self:read']];

    /** @return array{status: int, body: array<string, string>} */
    private function blockedResponse(): array
    {
        return ['status' => 403, 'body' => ['error_code' => 'client_blocked', 'message' => 'このOAuth2クライアントは管理者によってブロックされています。']];
    }

    private function refresh(string $refreshToken, Client $client): TestResponse
    {
        return $this->postJson('/oauth/token', [
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshToken,
            'client_id' => (string) $client->getKey(),
        ]);
    }

    private function clockIn(string $accessToken): TestResponse
    {
        return $this->mcpCall($accessToken, [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'clock_in', 'arguments' => (object) []],
        ]);
    }

    /** 失効していないこと(Passportトークン・連携の行・revoked監査行)を確かめる。 */
    private function assertNotRevoked(string $clientId): void
    {
        $this->assertGreaterThan(0, Passport::token()->newQuery()->where('client_id', $clientId)->where('revoked', false)->count());
        $this->assertSame(1, McpUserBackendToken::query()->where('passport_client_id', $clientId)->count());
        $this->assertSame(0, McpAuditLog::query()->where('result', McpAuditLog::RESULT_REVOKED)->count());
    }

    public function test_tool_call_with_client_blocked_is_a_tool_error_with_the_blocked_message_and_keeps_the_link(): void
    {
        $blocked = $this->blockedResponse();

        $client = $this->createClient(['https://blocked.example/cb'], 'Blocked');
        $tokens = $this->obtainTokens($client, self::SCOPES, 'blocked@example.com', 'backend-token-blocked');
        // 確認(/access/me)は通るが、実際の呼び出しの途中でブロックされた場合の応答。
        $this->fakeBackend([
            '*/access/me' => Http::response(self::ACCESS_OK, 200),
            '*/attendance/clock-in' => Http::response($blocked['body'], $blocked['status']),
        ]);

        $response = $this->clockIn($tokens['access_token'])->assertOk()->assertJsonPath('result.isError', true);

        $response->assertJsonPath('result.content.0.text', BackendLinkStoppedException::CLIENT_BLOCKED_MESSAGE);
        $this->assertStringNotContainsString('flow-office APIエラー', (string) $response->getContent());
        $this->assertNotRevoked((string) $client->getKey());

        $forbidden = McpAuditLog::query()->where('tool_name', 'clock_in')->where('result', McpAuditLog::RESULT_FORBIDDEN)->get();
        $this->assertCount(1, $forbidden);
        $this->assertSame(403, (int) $forbidden[0]->backend_status);
        $this->assertSame('/attendance/clock-in', $forbidden[0]->backend_path);
    }

    public function test_access_me_probe_with_client_blocked_lists_the_tools_and_a_call_gets_the_blocked_message_without_revoking(): void
    {
        $blocked = $this->blockedResponse();

        $client = $this->createClient();
        $tokens = $this->obtainTokens($client, self::SCOPES);
        $this->fakeBackend(['*/access/me' => Http::response($blocked['body'], $blocked['status'])]);

        // ブロック中は権限・機能が分からないため、業務ツールを全て出す(失効はしない)。
        $names = array_column($this->mcpCall($tokens['access_token'], ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertOk()->json('result.tools'), 'name');
        $this->assertContains('clock_in', $names);
        $this->assertContains('search_tools', $names);
        $this->assertNotRevoked((string) $client->getKey());

        // 呼び出しは「not found」にならず、ブロックの文言のツールエラーで止まる。backendへは送らない。
        $response = $this->clockIn($tokens['access_token'])->assertOk()->assertJsonPath('result.isError', true);
        $response->assertJsonPath('result.content.0.text', BackendLinkStoppedException::CLIENT_BLOCKED_MESSAGE);
        Http::assertNotSent(fn (HttpRequest $request) => str_contains($request->url(), '/attendance/clock-in'));
        $this->assertNotRevoked((string) $client->getKey());
        $this->assertSame(1, McpAuditLog::query()->where('tool_name', 'clock_in')->where('result', McpAuditLog::RESULT_FORBIDDEN)->count());
    }

    public function test_a_direct_call_after_a_client_blocked_probe_gives_the_blocked_message(): void
    {
        // 一覧・実行の判定を経ずツールを直接呼んだ場合(同じリクエスト内の確認でブロックを検出した場合)。
        $blocked = $this->blockedResponse();
        $client = $this->createClient();
        $this->actingAsLinkedUser(self::SCOPES, $client);
        $this->fakeBackend([
            '*/access/me' => Http::response($blocked['body'], $blocked['status']),
            '*/attendance/clock-in' => Http::response(['id' => 1], 201),
        ]);

        app()->forgetScopedInstances();
        $tool = app(ClockInTool::class);
        $session = app(BackendSession::class);
        $this->assertTrue($tool->shouldRegister($session));

        $response = $tool->handle(new Request([]), $session);

        $this->assertTrue($response->isError());
        $this->assertSame(BackendLinkStoppedException::CLIENT_BLOCKED_MESSAGE, $response->content()->toArray()['text']);
        Http::assertNotSent(fn (HttpRequest $request) => str_contains($request->url(), '/attendance/clock-in'));
        $this->assertSame(1, McpUserBackendToken::query()->where('passport_client_id', (string) $client->getKey())->count());
        $this->assertSame(0, McpAuditLog::query()->where('result', McpAuditLog::RESULT_REVOKED)->count());
    }

    public function test_refresh_is_not_refused_when_backend_says_client_blocked(): void
    {
        $blocked = $this->blockedResponse();

        $client = $this->createClient(['https://blocked-refresh.example/cb'], 'Blocked refresh');
        $tokens = $this->obtainTokens($client, self::SCOPES, 'blocked-refresh@example.com', 'backend-token-blocked-refresh');
        $this->fakeBackend(['*/access/me' => Http::response($blocked['body'], $blocked['status'])]);

        // 失効条件ではないため、リフレッシュは通る(解除すれば同じ連携のまま使える)。
        $refreshed = $this->refresh($tokens['refresh_token'], $client);
        $refreshed->assertOk();
        $this->assertNotNull($refreshed->json('access_token'));
        $this->assertNotRevoked((string) $client->getKey());
        $this->assertSame(1, McpAuditLog::query()->where('tool_name', 'oauth/refresh')->where('result', McpAuditLog::RESULT_SUCCESS)->count());
        $this->assertSame(0, McpAuditLog::query()->where('tool_name', 'oauth/refresh')->where('result', McpAuditLog::RESULT_FAILED)->count());
    }

    public function test_after_unblocking_the_same_token_works_again(): void
    {
        $blocked = $this->blockedResponse();

        $client = $this->createClient(['https://unblock.example/cb'], 'Unblock');
        $tokens = $this->obtainTokens($client, self::SCOPES, 'unblock@example.com', 'backend-token-unblock');

        $this->fakeBackend([
            '*/access/me' => Http::response($blocked['body'], $blocked['status']),
            '*/attendance/clock-in' => Http::response($blocked['body'], $blocked['status']),
        ]);
        $this->clockIn($tokens['access_token'])->assertOk()->assertJsonPath('result.content.0.text', BackendLinkStoppedException::CLIENT_BLOCKED_MESSAGE);
        $this->assertNotRevoked((string) $client->getKey());

        // ブロック解除。同じMCPトークンで再び使える。
        $this->fakeBackend([
            '*/access/me' => Http::response(self::ACCESS_OK, 200),
            '*/attendance/clock-in' => Http::response(['id' => 1], 201),
        ]);
        $this->clockIn($tokens['access_token'])->assertOk()->assertJsonPath('result.isError', false);
        $this->assertNotRevoked((string) $client->getKey());
    }
}
