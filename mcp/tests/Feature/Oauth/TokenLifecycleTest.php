<?php

namespace Tests\Feature\Oauth;

use App\Mcp\Support\BackendSession;
use App\Mcp\Tools\Clock\ClockInTool;
use App\Models\McpAuditLog;
use App\Models\McpUserBackendToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Laravel\Mcp\Request;
use Laravel\Passport\Passport;
use Tests\Concerns\DrivesOAuthFlow;
use Tests\Support\ContractFixtures;
use Tests\TestCase;

/**
 * T05: refresh・backendが拒否したときの失効(BackendSession::needsRevocation)。
 * 失効するのは、backendが401、または403+error_code=account_inactive(退職・無効化・停止)、または
 * /access/me の403(アカウント状態・ability不足)のとき。それ以外の403(機能停止・権限不足のルート)・5xx・
 * タイムアウトでは失効しない。失効時は監査に result='revoked' の1行(backend_status・backend_path付き)を残す。
 */
class TokenLifecycleTest extends TestCase
{
    use DrivesOAuthFlow, RefreshDatabase;

    private const SCOPES = ['attendance:self:read', 'attendance:self:clock'];

    private const ACCESS_OK = ['features' => ['attendance.clock', 'attendance.entry', 'attendance.timesheet'], 'permissions' => ['attendance.read', 'attendance.update'], 'token_scopes' => ['attendance:self:clock', 'attendance:self:read', 'profile:self:read']];

    private function refresh(string $refreshToken, \Laravel\Passport\Client $client): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/oauth/token', [
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshToken,
            'client_id' => (string) $client->getKey(),
        ]);
    }

    private function clockIn(string $accessToken): \Illuminate\Testing\TestResponse
    {
        return $this->mcpCall($accessToken, [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'clock_in', 'arguments' => (object) []],
        ]);
    }

    private function assertRevoked(string $clientId): void
    {
        $this->assertSame(0, Passport::token()->newQuery()->where('client_id', $clientId)->where('revoked', false)->count());
        $this->assertSame(0, Passport::refreshToken()->newQuery()->where('revoked', false)->count());
        $this->assertSame(0, McpUserBackendToken::query()->where('passport_client_id', $clientId)->count());
    }

    /** @return \Illuminate\Database\Eloquent\Collection<int, McpAuditLog> */
    private function revokedRows(string $toolName)
    {
        return McpAuditLog::query()->where('result', McpAuditLog::RESULT_REVOKED)->where('tool_name', $toolName)->get();
    }

    private function assertOneRevokedRow(string $toolName, int $status, string $path): void
    {
        $rows = $this->revokedRows($toolName);
        $this->assertCount(1, $rows, "revoked行({$toolName})は1行だけのはず");
        $this->assertSame($status, (int) $rows[0]->backend_status);
        $this->assertSame($path, $rows[0]->backend_path);
        // 同じリクエストに forbidden 行を重ねない。
        $this->assertSame(0, McpAuditLog::query()->where('tool_name', $toolName)->where('result', McpAuditLog::RESULT_FORBIDDEN)->count());
    }

    public function test_refresh_issues_new_tokens_and_the_old_refresh_token_cannot_be_reused(): void
    {
        $tokens = $this->obtainTokens($this->createClient(), self::SCOPES);
        $this->fakeAccess();

        $refreshed = $this->refresh($tokens['refresh_token'], $tokens['client']);
        $refreshed->assertOk();
        $this->assertNotSame($tokens['access_token'], $refreshed->json('access_token'));
        $this->assertNotSame($tokens['refresh_token'], $refreshed->json('refresh_token'));

        // 新しいアクセストークンでMCPを呼べる。
        $this->mcpCall($refreshed->json('access_token'), ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertOk();

        // 標準のローテーション: 使用済みのrefresh tokenは再利用できない。
        $this->refresh($tokens['refresh_token'], $tokens['client'])->assertStatus(400);
    }

    public function test_refresh_is_refused_and_revoked_when_backend_returns_401_on_access_me(): void
    {
        $client = $this->createClient(['https://c401.example/cb'], 'Client 401');
        $tokens = $this->obtainTokens($client, self::SCOPES);
        $this->fakeBackend(['*/access/me' => Http::response(['message' => 'Unauthenticated.'], 401)]);

        $response = $this->refresh($tokens['refresh_token'], $client);

        $response->assertStatus(400);
        $this->assertSame('invalid_grant', $response->json('error'));
        $this->assertRevoked((string) $client->getKey());
        $this->assertOneRevokedRow('oauth/refresh', 401, '/access/me');

        // 失効済みのアクセストークンはMCPで使えない。
        $this->mcpCall($tokens['access_token'], ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertStatus(401);
    }

    public function test_refresh_is_refused_and_revoked_when_access_me_returns_403_account_inactive(): void
    {
        // 契約フィクスチャ(backend/tests/Contracts/mcp)の本文・ステータスをそのまま使う。
        $fixture = ContractFixtures::response('access_me__account_inactive');
        $this->assertSame(403, $fixture['status']);

        $client = $this->createClient(['https://inactive.example/cb'], 'Inactive');
        $tokens = $this->obtainTokens($client, self::SCOPES);
        $this->fakeBackend(['*/access/me' => Http::response($fixture['body'], $fixture['status'])]);

        $response = $this->refresh($tokens['refresh_token'], $client);

        $response->assertStatus(400);
        $this->assertSame('invalid_grant', $response->json('error'));
        $this->assertRevoked((string) $client->getKey());
        $this->assertOneRevokedRow('oauth/refresh', 403, '/access/me');
    }

    public function test_refresh_is_refused_and_revoked_when_access_me_returns_403_without_error_code(): void
    {
        // /access/me の403(アカウント状態・ability不足)は、error_codeが無くても時間で回復しないため失効する。
        $client = $this->createClient(['https://c403.example/cb'], 'Client 403');
        $tokens = $this->obtainTokens($client, self::SCOPES);
        $this->fakeBackend(['*/access/me' => Http::response(['message' => 'no'], 403)]);

        $response = $this->refresh($tokens['refresh_token'], $client);

        $response->assertStatus(400);
        $this->assertSame('invalid_grant', $response->json('error'));
        $this->assertRevoked((string) $client->getKey());
        $this->assertOneRevokedRow('oauth/refresh', 403, '/access/me');
    }

    public function test_refresh_is_not_blocked_by_backend_5xx_or_timeouts(): void
    {
        $tokens = $this->obtainTokens($this->createClient(), self::SCOPES);
        $this->fakeBackend(['*/access/me' => Http::response(['message' => 'boom'], 503)]);

        $this->refresh($tokens['refresh_token'], $tokens['client'])->assertOk();

        $tokens2 = $this->obtainTokens($this->createClient(['https://other.example/cb'], 'Other'), self::SCOPES, 'hanako@example.com', 'hanako-token');
        $this->fakeBackend(['*/access/me' => fn () => throw new ConnectionException('timeout')]);

        $this->refresh($tokens2['refresh_token'], $tokens2['client'])->assertOk();

        // 失効の記録は残らない。
        $this->assertSame(0, McpAuditLog::query()->where('result', McpAuditLog::RESULT_REVOKED)->count());
    }

    public function test_expired_access_token_is_rejected(): void
    {
        $this->fakeAccess();

        // 既定のアクセストークンの有効期間は15分(Passport::tokensExpireIn)。
        $this->assertEquals(15 * 60, \Carbon\CarbonInterval::instance(Passport::tokensExpireIn())->totalSeconds);

        // 期限切れのトークン(JWTのexpが過去)は使えない。
        $expired = new \DateInterval('PT1S');
        $expired->invert = 1;
        Passport::tokensExpireIn($expired);
        $this->app->forgetInstance(\League\OAuth2\Server\AuthorizationServer::class);
        $other = $this->obtainTokens($this->createClient(), self::SCOPES);

        $this->mcpCall($other['access_token'], ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertStatus(401);
    }

    public function test_tool_call_with_backend_401_revokes_the_client_tokens_and_returns_401(): void
    {
        $client = $this->createClient(['https://c401.example/cb'], 'Client 401');
        $tokens = $this->obtainTokens($client, self::SCOPES, 'user401@example.com', 'backend-token-401');
        $this->fakeBackend([
            '*/access/me' => Http::response(self::ACCESS_OK, 200),
            '*/attendance/clock-in' => Http::response(['message' => 'Unauthenticated.'], 401),
        ]);

        $response = $this->clockIn($tokens['access_token']);

        $response->assertStatus(401);
        $this->assertStringContainsString('resource_metadata=', (string) $response->headers->get('WWW-Authenticate'));
        $this->assertRevoked((string) $client->getKey());
        $this->assertOneRevokedRow('clock_in', 401, '/attendance/clock-in');
        // 失効後は同じトークンで何も呼べない。
        $this->clockIn($tokens['access_token'])->assertStatus(401);
    }

    public function test_tool_call_with_backend_403_account_inactive_revokes_the_client_tokens_and_returns_401(): void
    {
        $fixture = ContractFixtures::response('access_me__account_inactive');
        $client = $this->createClient(['https://inactive-tool.example/cb'], 'Inactive tool');
        $tokens = $this->obtainTokens($client, self::SCOPES, 'inactive@example.com', 'backend-token-inactive');
        $this->fakeBackend([
            '*/access/me' => Http::response(self::ACCESS_OK, 200),
            '*/attendance/clock-in' => Http::response($fixture['body'], 403),
        ]);

        $this->clockIn($tokens['access_token'])->assertStatus(401);

        $this->assertRevoked((string) $client->getKey());
        $this->assertOneRevokedRow('clock_in', 403, '/attendance/clock-in');
    }

    public function test_tool_call_with_a_403_from_a_feature_or_permission_route_is_a_tool_error_and_keeps_the_link(): void
    {
        $client = $this->createClient(['https://feature.example/cb'], 'Feature');
        $tokens = $this->obtainTokens($client, self::SCOPES, 'feature@example.com', 'backend-token-feature');
        $this->fakeBackend([
            '*/access/me' => Http::response(self::ACCESS_OK, 200),
            '*/attendance/clock-in' => Http::response(['message' => 'この機能は現在利用できません。'], 403),
        ]);

        // 機能停止などの403はツールのエラーで返し、連携は失効させない。
        $this->clockIn($tokens['access_token'])->assertOk()->assertJsonPath('result.isError', true);

        $this->assertSame(1, McpUserBackendToken::query()->where('passport_client_id', (string) $client->getKey())->count());
        $this->assertGreaterThan(0, Passport::token()->newQuery()->where('client_id', (string) $client->getKey())->where('revoked', false)->count());
        $this->assertSame(0, McpAuditLog::query()->where('result', McpAuditLog::RESULT_REVOKED)->count());
        $forbidden = McpAuditLog::query()->where('tool_name', 'clock_in')->where('result', McpAuditLog::RESULT_FORBIDDEN)->get();
        $this->assertCount(1, $forbidden);
        $this->assertSame(403, (int) $forbidden[0]->backend_status);
        $this->assertSame('/attendance/clock-in', $forbidden[0]->backend_path);

        // 権限が戻れば、次の呼び出しから同じ連携で通る。
        $this->fakeBackend(['*/attendance/clock-in' => Http::response(['id' => 1], 201)]);
        $this->clockIn($tokens['access_token'])->assertOk()->assertJsonPath('result.isError', false);
    }

    public function test_tools_list_with_backend_401_revokes_once_and_returns_401(): void
    {
        $client = $this->createClient();
        $tokens = $this->obtainTokens($client, self::SCOPES);
        $this->fakeBackend(['*/access/me' => Http::response(['message' => 'Unauthenticated.'], 401)]);

        $this->mcpCall($tokens['access_token'], ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertStatus(401);

        $this->assertRevoked((string) $tokens['client']->getKey());
        // 一覧の8ツールが全て確認しても、失効の記録は1行だけ。
        $this->assertOneRevokedRow('tools/list', 401, '/access/me');
    }

    public function test_tools_list_with_access_me_403_or_account_inactive_revokes_and_returns_401(): void
    {
        $fixture = ContractFixtures::response('access_me__account_inactive');
        foreach ([['body' => ['message' => 'no'], 'label' => 'plain'], ['body' => $fixture['body'], 'label' => 'account_inactive']] as $case) {
            $client = $this->createClient(['https://list-'.$case['label'].'.example/cb'], 'List '.$case['label']);
            $tokens = $this->obtainTokens($client, self::SCOPES, $case['label'].'@example.com', 'token-'.$case['label']);
            $this->fakeBackend(['*/access/me' => Http::response($case['body'], 403)]);

            $this->mcpCall($tokens['access_token'], ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertStatus(401);

            $this->assertRevoked((string) $client->getKey());
        }

        $this->assertSame(2, McpAuditLog::query()->where('result', McpAuditLog::RESULT_REVOKED)->where('tool_name', 'tools/list')->count());
    }

    public function test_search_tools_with_access_me_401_revokes_once_under_search_tools(): void
    {
        $client = $this->createClient();
        $tokens = $this->obtainTokens($client, self::SCOPES);
        $this->fakeBackend(['*/access/me' => Http::response(['message' => 'Unauthenticated.'], 401)]);

        $this->mcpCall($tokens['access_token'], [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'search_tools', 'arguments' => ['query' => '勤怠', 'limit' => 50]],
        ])->assertStatus(401);

        $this->assertRevoked((string) $client->getKey());
        $this->assertOneRevokedRow('search_tools', 401, '/access/me');
    }

    public function test_tools_list_with_access_me_5xx_does_not_revoke_and_lists_no_business_tools(): void
    {
        $client = $this->createClient();
        $tokens = $this->obtainTokens($client, self::SCOPES);
        $this->fakeBackend(['*/access/me' => Http::response(['message' => 'boom'], 500)]);

        $response = $this->mcpCall($tokens['access_token'], ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertOk();

        $names = array_column($response->json('result.tools'), 'name');
        $this->assertSame([], array_diff($names, ['search_tools', 'execute_tools']));
        $this->assertSame(1, McpUserBackendToken::query()->where('passport_client_id', (string) $client->getKey())->count());
        $this->assertSame(0, McpAuditLog::query()->where('result', McpAuditLog::RESULT_REVOKED)->count());
    }

    public function test_backend_5xx_during_a_tool_call_is_a_tool_error_and_does_not_revoke(): void
    {
        $tokens = $this->obtainTokens($this->createClient(), self::SCOPES);

        $this->fakeBackend(['*/access/me' => Http::response(self::ACCESS_OK, 200), '*/attendance/clock-in' => Http::response(['message' => 'server error'], 500)]);
        $this->clockIn($tokens['access_token'])->assertOk()->assertJsonPath('result.isError', true);

        $this->assertSame(1, McpUserBackendToken::query()->count());
        $this->assertGreaterThan(0, Passport::token()->newQuery()->where('revoked', false)->count());

        $this->fakeBackend(['*/attendance/clock-in' => Http::response(['id' => 1], 201)]);
        $this->clockIn($tokens['access_token'])->assertOk()->assertJsonPath('result.isError', false);
    }

    public function test_backend_timeouts_are_tool_errors_with_the_message_for_each_kind_and_do_not_revoke(): void
    {
        $client = $this->createClient();
        $tokens = $this->obtainTokens($client, self::SCOPES);
        $read = fn () => $this->mcpCall($tokens['access_token'], [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'get_my_attendance_day', 'arguments' => ['date' => '2026-12-22']],
        ]);

        // 1. 本体のGETのタイムアウト: 操作は変更していない。
        $this->fakeBackend(['*/access/me' => Http::response(self::ACCESS_OK, 200), '*/attendance/months/*' => fn () => throw new ConnectionException('timeout')]);
        $read()->assertOk()->assertJsonPath('result.isError', true);
        $this->assertStringContainsString('操作は変更していません。再試行できます。', (string) $read()->json('result.content.0.text'));

        // 2. 本体のPOSTのタイムアウト: 操作は実行済みの可能性がある。
        $this->fakeBackend(['*/attendance/clock-in' => fn () => throw new ConnectionException('timeout')]);
        $clock = $this->clockIn($tokens['access_token']);
        $clock->assertOk()->assertJsonPath('result.isError', true);
        $this->assertStringContainsString('操作は実行済みの可能性があります。再実行する前に現在の状態を確認してください。', (string) $clock->json('result.content.0.text'));

        // 3. 確認(/access/me)が到達不能: 一覧・実行の判定でツールが外れ、protocolでは not found(-32602)になる。
        //    backendの操作(POST)は行われない。
        $this->fakeBackend(['*/access/me' => fn () => throw new ConnectionException('timeout')]);
        $sentBefore = Http::recorded(fn ($request) => str_contains($request->url(), '/attendance/clock-in'))->count();
        $this->clockIn($tokens['access_token'])->assertStatus(400)->assertJsonPath('error.code', -32602);
        $this->assertSame($sentBefore, Http::recorded(fn ($request) => str_contains($request->url(), '/attendance/clock-in'))->count());

        $this->assertSame(1, McpUserBackendToken::query()->where('passport_client_id', (string) $client->getKey())->count());
        $this->assertSame(0, McpAuditLog::query()->where('result', McpAuditLog::RESULT_REVOKED)->count());
        $this->assertSame(0, McpAuditLog::query()->where('result', McpAuditLog::RESULT_FORBIDDEN)->count());
    }

    public function test_an_unreachable_access_check_gives_the_probe_message_from_the_tool_and_does_not_revoke(): void
    {
        // 一覧・実行の判定を経ずツールのhandleを直接呼んだ場合(同じリクエスト内で再確認される)の文言。
        $this->actingAsLinkedUser(['attendance:self:clock']);
        $this->fakeBackend([
            '*/access/me' => fn () => throw new ConnectionException('timeout'),
            '*/attendance/clock-in' => Http::response(['id' => 1], 201),
        ]);

        app()->forgetScopedInstances();
        $response = app(ClockInTool::class)->handle(new Request([]), app(BackendSession::class));

        $this->assertTrue($response->isError());
        $this->assertSame('flow-officeの応答がありません。操作は実行していません。時間をおいて再試行してください。', $response->content()->toArray()['text']);
        Http::assertNotSent(fn (HttpRequest $request) => str_contains($request->url(), '/attendance/clock-in'));
        $this->assertSame(0, McpAuditLog::query()->where('result', McpAuditLog::RESULT_REVOKED)->count());
        $this->assertSame(1, McpAuditLog::query()->where('result', McpAuditLog::RESULT_BACKEND_ERROR)->count());
    }

    public function test_revocation_only_affects_the_rejected_client_of_the_same_user(): void
    {
        $clientA = $this->createClient(['https://a.example/cb'], 'Client A');
        $clientB = $this->createClient(['https://b.example/cb'], 'Client B');
        $a = $this->obtainTokens($clientA, self::SCOPES, 'taro@example.com', 'token-a');
        $b = $this->obtainTokens($clientB, self::SCOPES, 'taro@example.com', 'token-b');

        // クライアントAの連携トークンだけをbackendが拒否する。
        $this->fakeBackend([
            '*/access/me' => function ($request) {
                return $request->hasHeader('Authorization', 'Bearer token-a')
                    ? Http::response(['message' => 'Unauthenticated.'], 401)
                    : Http::response(self::ACCESS_OK, 200);
            },
            '*/attendance/clock-in' => Http::response(['id' => 1], 201),
        ]);

        $this->clockIn($a['access_token'])->assertStatus(401);
        $this->clockIn($b['access_token'])->assertOk()->assertJsonPath('result.isError', false);

        $this->assertSame(0, McpUserBackendToken::query()->where('passport_client_id', $clientA->getKey())->count());
        $this->assertSame(1, McpUserBackendToken::query()->where('passport_client_id', $clientB->getKey())->count());
    }
}
