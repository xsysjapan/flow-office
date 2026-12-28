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
use Tests\Support\ContractFixtures;
use Tests\TestCase;

/**
 * 連携の無効化(backendの403 error_code=integration_disabled)。無効化は失効ではない(連携・トークンは残す)。
 * 有効化すれば同じトークンで再び使える。契約フィクスチャ access_me__integration_disabled.json を backend の応答として使う。
 */
class IntegrationDisabledTest extends TestCase
{
    use DrivesOAuthFlow, RefreshDatabase;

    private const SCOPES = ['attendance:self:read', 'attendance:self:clock'];

    private const ACCESS_OK = ['features' => ['attendance.clock', 'attendance.entry', 'attendance.timesheet'], 'permissions' => ['attendance.read', 'attendance.update'], 'token_scopes' => ['attendance:self:clock', 'attendance:self:read', 'profile:self:read']];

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

    public function test_tool_call_with_integration_disabled_is_a_tool_error_with_the_dedicated_message_and_keeps_the_link(): void
    {
        $fixture = ContractFixtures::response('access_me__integration_disabled');
        $this->assertSame(403, $fixture['status']);

        $client = $this->createClient(['https://disabled.example/cb'], 'Disabled');
        $tokens = $this->obtainTokens($client, self::SCOPES, 'disabled@example.com', 'backend-token-disabled');
        // 確認(/access/me)は通るが、実際の呼び出しの途中で無効化された場合の応答。
        $this->fakeBackend([
            '*/access/me' => Http::response(self::ACCESS_OK, 200),
            '*/attendance/clock-in' => Http::response($fixture['body'], $fixture['status']),
        ]);

        $response = $this->clockIn($tokens['access_token'])->assertOk()->assertJsonPath('result.isError', true);

        $response->assertJsonPath('result.content.0.text', BackendLinkStoppedException::INTEGRATION_DISABLED_MESSAGE);
        $this->assertStringNotContainsString('flow-office APIエラー', (string) $response->getContent());
        $this->assertNotRevoked((string) $client->getKey());

        $forbidden = McpAuditLog::query()->where('tool_name', 'clock_in')->where('result', McpAuditLog::RESULT_FORBIDDEN)->get();
        $this->assertCount(1, $forbidden);
        $this->assertSame(403, (int) $forbidden[0]->backend_status);
        $this->assertSame('/attendance/clock-in', $forbidden[0]->backend_path);
    }

    public function test_access_me_probe_with_integration_disabled_lists_the_tools_and_a_call_gets_the_dedicated_message_without_revoking(): void
    {
        $fixture = ContractFixtures::response('access_me__integration_disabled');

        $client = $this->createClient();
        $tokens = $this->obtainTokens($client, self::SCOPES);
        $this->fakeBackend(['*/access/me' => Http::response($fixture['body'], $fixture['status'])]);

        // 無効化中は権限・機能が分からないため、業務ツールを全て出す(失効はしない)。
        $names = array_column($this->mcpCall($tokens['access_token'], ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertOk()->json('result.tools'), 'name');
        $this->assertContains('clock_in', $names);
        $this->assertContains('search_tools', $names);
        $this->assertNotRevoked((string) $client->getKey());

        // 検索(空の検索語でカタログを返す)にも出る。
        $found = $this->mcpCall($tokens['access_token'], ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'search_tools', 'arguments' => ['query' => '', 'limit' => 50]]])->assertOk();
        $this->assertContains('get_my_profile', array_column(json_decode((string) $found->json('result.content.0.text'), true)['tools'], 'name'));

        // 呼び出しは「not found」にならず、専用文言のツールエラーで止まる。backendへは送らない。
        $response = $this->clockIn($tokens['access_token'])->assertOk()->assertJsonPath('result.isError', true);
        $response->assertJsonPath('result.content.0.text', BackendLinkStoppedException::INTEGRATION_DISABLED_MESSAGE);
        Http::assertNotSent(fn (HttpRequest $request) => str_contains($request->url(), '/attendance/clock-in'));
        $this->assertNotRevoked((string) $client->getKey());
        $this->assertSame(1, McpAuditLog::query()->where('tool_name', 'clock_in')->where('result', McpAuditLog::RESULT_FORBIDDEN)->count());
    }

    public function test_an_integration_disabled_probe_lists_the_tool_and_the_direct_call_gives_the_dedicated_message(): void
    {
        // 一覧・実行の判定を経ずツールを直接呼んだ場合(同じリクエスト内の確認で無効化を検出した場合)。
        $fixture = ContractFixtures::response('access_me__integration_disabled');
        $client = $this->createClient();
        $this->actingAsLinkedUser(self::SCOPES, $client);
        $this->fakeBackend([
            '*/access/me' => Http::response($fixture['body'], $fixture['status']),
            '*/attendance/clock-in' => Http::response(['id' => 1], 201),
        ]);

        app()->forgetScopedInstances();
        $tool = app(ClockInTool::class);
        $session = app(BackendSession::class);
        $this->assertTrue($tool->shouldRegister($session));

        $response = $tool->handle(new Request([]), $session);

        $this->assertTrue($response->isError());
        $this->assertSame(BackendLinkStoppedException::INTEGRATION_DISABLED_MESSAGE, $response->content()->toArray()['text']);
        Http::assertNotSent(fn (HttpRequest $request) => str_contains($request->url(), '/attendance/clock-in'));
        $this->assertSame(1, McpUserBackendToken::query()->where('passport_client_id', (string) $client->getKey())->count());
        $this->assertSame(0, McpAuditLog::query()->where('result', McpAuditLog::RESULT_REVOKED)->count());
        $this->assertSame(1, McpAuditLog::query()->where('tool_name', 'clock_in')->where('result', McpAuditLog::RESULT_FORBIDDEN)->count());
    }

    public function test_refresh_is_not_refused_when_backend_says_integration_disabled(): void
    {
        $fixture = ContractFixtures::response('access_me__integration_disabled');

        $client = $this->createClient(['https://disabled-refresh.example/cb'], 'Disabled refresh');
        $tokens = $this->obtainTokens($client, self::SCOPES, 'disabled-refresh@example.com', 'backend-token-disabled-refresh');
        $this->fakeBackend(['*/access/me' => Http::response($fixture['body'], $fixture['status'])]);

        // 失効条件ではないため、リフレッシュは通る(トークンを発行し直す。利用者が有効化すれば同じ連携のまま使える)。
        $refreshed = $this->refresh($tokens['refresh_token'], $client);
        $refreshed->assertOk();
        $this->assertNotNull($refreshed->json('access_token'));
        $this->assertNotRevoked((string) $client->getKey());
        // 成功したリフレッシュは監査(oauth/refresh・result=success)に1行残る。失効・拒否の行は残らない。
        $this->assertSame(1, McpAuditLog::query()->where('tool_name', 'oauth/refresh')->where('result', McpAuditLog::RESULT_SUCCESS)->count());
        $this->assertSame(0, McpAuditLog::query()->where('tool_name', 'oauth/refresh')->where('result', McpAuditLog::RESULT_FAILED)->count());
    }

    public function test_a_403_on_a_tool_route_with_another_error_code_is_still_a_generic_tool_error_and_keeps_the_link(): void
    {
        $client = $this->createClient(['https://other-code.example/cb'], 'Other code');
        $tokens = $this->obtainTokens($client, self::SCOPES, 'other-code@example.com', 'backend-token-other-code');
        $this->fakeBackend([
            '*/access/me' => Http::response(self::ACCESS_OK, 200),
            '*/attendance/clock-in' => Http::response(['error_code' => 'feature_disabled', 'message' => 'この機能は現在利用できません。'], 403),
        ]);

        $response = $this->clockIn($tokens['access_token'])->assertOk()->assertJsonPath('result.isError', true);

        $this->assertStringContainsString('flow-office APIエラー(HTTP 403)', (string) $response->json('result.content.0.text'));
        $this->assertNotRevoked((string) $client->getKey());
    }

    public function test_access_me_403_with_another_error_code_still_revokes(): void
    {
        // 回帰: /access/me の403は error_code が無い・別の値でも従来どおり失効する(無効化の値だけを除外する)。
        $client = $this->createClient(['https://other-probe.example/cb'], 'Other probe');
        $tokens = $this->obtainTokens($client, self::SCOPES, 'other-probe@example.com', 'backend-token-other-probe');
        $this->fakeBackend(['*/access/me' => Http::response(['error_code' => 'feature_disabled', 'message' => 'no'], 403)]);

        $this->mcpCall($tokens['access_token'], ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertStatus(401);

        $this->assertSame(0, McpUserBackendToken::query()->where('passport_client_id', (string) $client->getKey())->count());
        $this->assertSame(1, McpAuditLog::query()->where('result', McpAuditLog::RESULT_REVOKED)->where('tool_name', 'tools/list')->count());
    }

    public function test_after_enabling_the_same_token_works_again(): void
    {
        $fixture = ContractFixtures::response('access_me__integration_disabled');

        $client = $this->createClient(['https://re-enable.example/cb'], 'Re-enable');
        $tokens = $this->obtainTokens($client, self::SCOPES, 're-enable@example.com', 'backend-token-re-enable');

        // 無効化中は使えない(失効しない)。
        $this->fakeBackend([
            '*/access/me' => Http::response($fixture['body'], $fixture['status']),
            '*/attendance/clock-in' => Http::response($fixture['body'], $fixture['status']),
        ]);
        $this->clockIn($tokens['access_token'])->assertOk()->assertJsonPath('result.content.0.text', BackendLinkStoppedException::INTEGRATION_DISABLED_MESSAGE);
        $this->assertNotRevoked((string) $client->getKey());

        // 有効化(backendが200を返すようになる)。同じMCPトークンで再び使える。
        $this->fakeBackend([
            '*/access/me' => Http::response(self::ACCESS_OK, 200),
            '*/attendance/clock-in' => Http::response(['id' => 1], 201),
        ]);
        $this->clockIn($tokens['access_token'])->assertOk()->assertJsonPath('result.isError', false);
        $this->assertNotRevoked((string) $client->getKey());
    }
}
