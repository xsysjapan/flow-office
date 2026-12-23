<?php

namespace Tests\Feature\Oauth;

use App\Models\McpAuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\DrivesOAuthFlow;
use Tests\TestCase;

/**
 * T14: 連携トークン・ワンタイムコード・共有シークレット・署名鍵・Passportトークンが、
 * ログ・監査ログ・エラー応答に出ないこと(成功・失敗の両経路)。
 */
class SecretsNotLoggedTest extends TestCase
{
    use DrivesOAuthFlow, RefreshDatabase;

    private string $logFile;

    protected function setUp(): void
    {
        parent::setUp();
        $this->logFile = sys_get_temp_dir().'/mcp-test-'.uniqid().'.log';
        config(['logging.default' => 'single', 'logging.channels.single.path' => $this->logFile, 'logging.channels.single.level' => 'debug']);
        app('log')->forgetChannel('single');
    }

    protected function tearDown(): void
    {
        @unlink($this->logFile);
        parent::tearDown();
    }

    public function test_no_secret_appears_in_logs_audit_or_error_responses(): void
    {
        $secrets = ['backend-secret-token-ABC', 'one-time-code-SECRET', self::LINK_SHARED_SECRET, self::LINK_REQUEST_KEY];
        $client = $this->createClient();
        $this->fakeExchange(token: 'backend-secret-token-ABC');
        $this->fakeBackend(['*/access/me' => Http::response(['features' => ['attendance.clock', 'attendance.entry'], 'permissions' => ['attendance.read', 'attendance.update'], 'token_scopes' => ['attendance:self:clock', 'profile:self:read']], 200), '*/attendance/clock-in' => Http::response(['message' => 'server error'], 500)]);

        $pkce = $this->pkce();
        $params = $this->redirectParams($this->authorizeThroughApprovalPage($this->authorizeQuery($client, $pkce['challenge']), 'one-time-code-SECRET'));
        $token = $this->exchangeCode($client, $params['code'], $pkce['verifier']);
        $token->assertOk();
        $secrets[] = $token->json('access_token');
        $secrets[] = $token->json('refresh_token');

        $responses = [$this->mcpCall($token->json('access_token'), ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'clock_in', 'arguments' => (object) []]])->getContent()];

        // 交換失敗の経路。
        $this->flushSession();
        $this->fakeBackend(['*/integrations/mcp-link/exchange' => Http::response(['message' => 'bad one-time-code-SECRET'], 422)]);
        $this->authorize($this->authorizeQuery($client, $this->pkce()['challenge']));
        $this->get('/oauth/login');
        $responses[] = $this->get('/oauth/link/callback?code=one-time-code-SECRET')->getContent();

        $dump = (string) @file_get_contents($this->logFile)
            .json_encode(McpAuditLog::query()->get()->toArray())
            .implode('', $responses);
        foreach ($secrets as $secret) {
            $this->assertStringNotContainsString((string) $secret, $dump);
        }
        $this->assertGreaterThan(0, McpAuditLog::query()->count());
    }

    public function test_no_secret_or_input_value_appears_in_the_revocation_audit_row_or_logs(): void
    {
        $secrets = ['backend-secret-token-REVOKE', self::LINK_SHARED_SECRET, self::LINK_REQUEST_KEY];
        $client = $this->createClient();
        $this->fakeExchange(token: 'backend-secret-token-REVOKE');
        $this->fakeBackend([
            '*/access/me' => Http::response(['features' => ['attendance.entry', 'attendance.timesheet'], 'permissions' => ['attendance.read'], 'token_scopes' => ['attendance:self:read', 'profile:self:read']], 200),
            '*/attendance/months/*' => Http::response(['message' => 'Unauthenticated.'], 401),
        ]);

        $pkce = $this->pkce();
        $params = $this->redirectParams($this->authorizeThroughApprovalPage($this->authorizeQuery($client, $pkce['challenge']), 'one-time-code-REVOKE'));
        $token = $this->exchangeCode($client, $params['code'], $pkce['verifier']);
        $token->assertOk();
        $secrets[] = $token->json('access_token');
        $secrets[] = $token->json('refresh_token');

        // 入力値(日付)を含む呼び出しで、backendが401を返して失効する。
        $this->mcpCall($token->json('access_token'), [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'get_my_attendance_day', 'arguments' => ['date' => '2026-12-22']],
        ])->assertStatus(401);

        $revoked = McpAuditLog::query()->where('result', McpAuditLog::RESULT_REVOKED)->get();
        $this->assertCount(1, $revoked);
        $this->assertSame('/attendance/months/2026-12', $revoked[0]->backend_path);

        $dump = (string) @file_get_contents($this->logFile).json_encode(McpAuditLog::query()->get()->toArray());
        foreach ($secrets as $secret) {
            $this->assertStringNotContainsString((string) $secret, $dump);
        }
        $this->assertStringNotContainsString('2026-12-22', $dump);
    }

    public function test_the_owner_email_is_not_logged_on_the_revocation_notice_path(): void
    {
        $email = 'notice-owner@example.com';
        $secrets = [$email, 'backend-notice-token', self::LINK_SHARED_SECRET];
        $client = $this->createClient(['https://notice-secret.example/cb'], 'Notice secret');
        $tokens = $this->obtainTokens($client, ['attendance:self:clock', 'attendance:self:read'], $email, 'backend-notice-token');
        $this->fakeBackend([
            '*/access/me' => Http::response(['features' => ['attendance.clock', 'attendance.entry', 'attendance.timesheet'], 'permissions' => ['attendance.read', 'attendance.update'], 'token_scopes' => ['attendance:self:clock', 'attendance:self:read', 'profile:self:read']], 200),
            '*/attendance/clock-in' => Http::response(['message' => 'Unauthenticated.'], 401),
            // 通知は失敗する(タイムアウト)。失敗の経路でもメールがログ・監査に出ないこと。
            '*/integrations/mcp-link/revoke' => function () {
                throw new \Illuminate\Http\Client\ConnectionException('Operation timed out');
            },
        ]);

        $this->mcpCall($tokens['access_token'], ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'clock_in', 'arguments' => (object) []]])
            ->assertStatus(401);

        $dump = (string) @file_get_contents($this->logFile).json_encode(McpAuditLog::query()->get()->toArray());
        $this->assertSame(1, \App\Models\PendingIntegrationRevocation::query()->count(), 'the failed notice is kept for retry');
        foreach ($secrets as $secret) {
            $this->assertStringNotContainsString((string) $secret, $dump);
        }
    }
}
