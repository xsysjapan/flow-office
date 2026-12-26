<?php

namespace Tests\Feature\Oauth;

use App\Models\McpAuditLog;
use App\Models\McpUserBackendToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Passport\Passport;
use Tests\Concerns\DrivesOAuthFlow;
use Tests\TestCase;

/**
 * リフレッシュ(/oauth/token の grant_type=refresh_token)の結果を監査(mcp_audit_logs・tool_name='oauth/refresh')に残す。
 * 成功・失敗とも1行。失敗は理由コード(detail: reason=…; http=…; error=…)と、連携の確認で失敗したときの
 * backend_status・backend_path を残す。トークン・リフレッシュトークン・秘密・リクエスト本文は残さない。
 * 応答(ステータス・本文)は監査の有無で変わらない。
 */
class RefreshAuditTest extends TestCase
{
    use DrivesOAuthFlow, RefreshDatabase;

    private const SCOPES = ['attendance:self:read', 'attendance:self:clock'];

    private function refresh(array $body): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/oauth/token', ['grant_type' => 'refresh_token', ...$body]);
    }

    private function onlyRefreshRow(): McpAuditLog
    {
        $rows = McpAuditLog::query()->where('tool_name', 'oauth/refresh')->orderBy('id')->get();
        $this->assertCount(1, $rows, 'oauth/refresh の行は1行のはず');

        return $rows[0];
    }

    private function lastRefreshRow(): McpAuditLog
    {
        $rows = McpAuditLog::query()->where('tool_name', 'oauth/refresh')->orderBy('id')->get();

        return $rows->last();
    }

    private function userIdOf(\Laravel\Passport\Client $client): int
    {
        return (int) Passport::token()->newQuery()->where('client_id', (string) $client->getKey())->value('user_id');
    }

    public function test_successful_refresh_is_recorded_with_client_and_user(): void
    {
        $client = $this->createClient(['https://refresh-audit.example/cb'], 'Refresh audit');
        $tokens = $this->obtainTokens($client, self::SCOPES, 'refresh-audit@example.com', 'backend-plain-token');
        $this->fakeAccess();

        $this->refresh(['refresh_token' => $tokens['refresh_token'], 'client_id' => (string) $client->getKey()])->assertOk();

        $row = $this->onlyRefreshRow();
        $this->assertSame(McpAuditLog::RESULT_SUCCESS, $row->result);
        $this->assertSame((string) $client->getKey(), $row->client_id);
        $this->assertSame($this->userIdOf($client), (int) $row->mcp_user_id);
        $this->assertSame('http=200', $row->detail);
        $this->assertNull($row->backend_status);
        $this->assertNull($row->backend_path);
    }

    public function test_refresh_with_an_unknown_client_is_recorded_as_client_not_found(): void
    {
        $client = $this->createClient();
        $tokens = $this->obtainTokens($client, self::SCOPES);

        $this->refresh(['refresh_token' => $tokens['refresh_token'], 'client_id' => '999999'])
            ->assertStatus(401)
            ->assertJsonPath('error', 'invalid_client');

        $row = $this->onlyRefreshRow();
        $this->assertSame(McpAuditLog::RESULT_FAILED, $row->result);
        $this->assertSame('999999', $row->client_id);
        $this->assertNull($row->mcp_user_id);
        $this->assertSame('reason=invalid_client_not_found; http=401; error=invalid_client', $row->detail);
    }

    public function test_refresh_without_client_id_is_recorded_as_client_id_missing(): void
    {
        $client = $this->createClient();
        $tokens = $this->obtainTokens($client, self::SCOPES);

        $this->refresh(['refresh_token' => $tokens['refresh_token']])
            ->assertStatus(400)
            ->assertJsonPath('error', 'invalid_request');

        $row = $this->onlyRefreshRow();
        $this->assertSame(McpAuditLog::RESULT_FAILED, $row->result);
        $this->assertNull($row->client_id);
        $this->assertNull($row->mcp_user_id);
        $this->assertSame('reason=client_id_missing; http=400; error=invalid_request', $row->detail);
    }

    public function test_refresh_without_a_backend_link_row_is_recorded_as_backend_link_missing(): void
    {
        $client = $this->createClient();
        $tokens = $this->obtainTokens($client, self::SCOPES);
        McpUserBackendToken::query()->where('passport_client_id', (string) $client->getKey())->delete();

        $this->refresh(['refresh_token' => $tokens['refresh_token'], 'client_id' => (string) $client->getKey()])
            ->assertStatus(400)
            ->assertJsonPath('error', 'invalid_grant');

        $row = $this->onlyRefreshRow();
        $this->assertSame(McpAuditLog::RESULT_FAILED, $row->result);
        $this->assertSame((string) $client->getKey(), $row->client_id);
        $this->assertSame($this->userIdOf($client), (int) $row->mcp_user_id);
        $this->assertNull($row->backend_status);
        $this->assertSame('reason=backend_link_missing; http=400; error=invalid_grant', $row->detail);
    }

    public function test_refresh_refused_by_backend_401_on_access_me_is_recorded_as_backend_check_failed(): void
    {
        $client = $this->createClient();
        $tokens = $this->obtainTokens($client, self::SCOPES);
        $this->fakeBackend(['*/access/me' => Http::response(['message' => 'Unauthenticated.'], 401)]);

        $this->refresh(['refresh_token' => $tokens['refresh_token'], 'client_id' => (string) $client->getKey()])
            ->assertStatus(400)
            ->assertJsonPath('error', 'invalid_grant');

        // 失効の記録(revoked)は従来どおり残る。リフレッシュの結果(failed)は別の1行。
        $this->assertSame(1, McpAuditLog::query()->where('result', McpAuditLog::RESULT_REVOKED)->where('tool_name', 'oauth/refresh')->count());

        $row = McpAuditLog::query()->where('tool_name', 'oauth/refresh')->where('result', McpAuditLog::RESULT_FAILED)->sole();
        $this->assertSame((string) $client->getKey(), $row->client_id);
        $this->assertSame($this->userIdOf($client), (int) $row->mcp_user_id);
        $this->assertSame(401, (int) $row->backend_status);
        $this->assertSame('/access/me', $row->backend_path);
        $this->assertSame('reason=backend_check_failed; http=400; error=invalid_grant', $row->detail);
    }

    public function test_reusing_a_rotated_refresh_token_is_recorded_as_reuse_detected_with_the_revoked_row_count(): void
    {
        $client = $this->createClient();
        $tokens = $this->obtainTokens($client, self::SCOPES);
        $this->fakeAccess();

        $refreshed = $this->refresh(['refresh_token' => $tokens['refresh_token'], 'client_id' => (string) $client->getKey()])->assertOk();
        $this->refresh(['refresh_token' => $tokens['refresh_token'], 'client_id' => (string) $client->getKey()])
            ->assertStatus(400)
            ->assertJsonPath('error', 'invalid_grant');

        // 再利用の検知は系列の失効を伴うので result='revoked'。失効した行数は後継のリフレッシュ行とそのアクセストークン行の2つ。
        $this->assertCount(2, McpAuditLog::query()->where('tool_name', 'oauth/refresh')->get());
        $row = $this->lastRefreshRow();
        $this->assertSame(McpAuditLog::RESULT_REVOKED, $row->result);
        $this->assertSame((string) $client->getKey(), $row->client_id);
        $this->assertSame($this->userIdOf($client), (int) $row->mcp_user_id);
        $this->assertSame('reason=refresh_token_reuse_detected; http=400; error=invalid_grant; revoked_rows=2', $row->detail);

        // 値は残らない。
        $dump = json_encode($row->toArray());
        $this->assertNotFalse($dump);
        foreach ([$tokens['refresh_token'], $refreshed->json('refresh_token'), $refreshed->json('access_token')] as $secret) {
            $this->assertStringNotContainsString((string) $secret, $dump);
        }
    }

    public function test_an_expired_refresh_token_is_recorded_as_refresh_token_expired(): void
    {
        $client = $this->createClient();
        // 有効期限が過去のリフレッシュトークンを発行する(league の期限判定は time() で、Carbon の travel は効かない)。
        $past = new \DateInterval('P1D');
        $past->invert = 1;
        Passport::refreshTokensExpireIn($past);
        $this->app->forgetInstance(\League\OAuth2\Server\AuthorizationServer::class);
        $tokens = $this->obtainTokens($client, self::SCOPES);
        Passport::refreshTokensExpireIn(\Carbon\CarbonInterval::days(30));
        $this->app->forgetInstance(\League\OAuth2\Server\AuthorizationServer::class);

        $this->refresh(['refresh_token' => $tokens['refresh_token'], 'client_id' => (string) $client->getKey()])
            ->assertStatus(400)
            ->assertJsonPath('error', 'invalid_grant');

        $row = $this->onlyRefreshRow();
        $this->assertSame(McpAuditLog::RESULT_FAILED, $row->result);
        $this->assertSame($this->userIdOf($client), (int) $row->mcp_user_id);
        $this->assertSame('reason=refresh_token_expired; http=400; error=invalid_grant', $row->detail);
    }

    public function test_a_refresh_token_of_another_client_is_recorded_as_client_mismatch(): void
    {
        $clientA = $this->createClient(['https://audit-a.example/cb'], 'Audit A');
        $clientB = $this->createClient(['https://audit-b.example/cb'], 'Audit B');
        $tokens = $this->obtainTokens($clientA, self::SCOPES);

        $this->refresh(['refresh_token' => $tokens['refresh_token'], 'client_id' => (string) $clientB->getKey()])
            ->assertStatus(400)
            ->assertJsonPath('error', 'invalid_grant');

        $row = $this->onlyRefreshRow();
        $this->assertSame(McpAuditLog::RESULT_FAILED, $row->result);
        $this->assertSame((string) $clientB->getKey(), $row->client_id);
        $this->assertSame('reason=refresh_token_client_mismatch; http=400; error=invalid_grant', $row->detail);
    }

    public function test_a_malformed_refresh_token_is_recorded_as_refresh_token_malformed(): void
    {
        $client = $this->createClient();
        $this->obtainTokens($client, self::SCOPES);

        $this->refresh(['refresh_token' => 'not-an-encrypted-refresh-token', 'client_id' => (string) $client->getKey()])
            ->assertStatus(400)
            ->assertJsonPath('error', 'invalid_grant');

        $row = $this->onlyRefreshRow();
        $this->assertSame(McpAuditLog::RESULT_FAILED, $row->result);
        $this->assertSame('reason=refresh_token_malformed; http=400; error=invalid_grant', $row->detail);
    }

    public function test_a_refresh_token_without_a_row_is_recorded_as_refresh_token_invalid(): void
    {
        $client = $this->createClient();
        $tokens = $this->obtainTokens($client, self::SCOPES);
        DB::table('oauth_refresh_tokens')->delete();

        $this->refresh(['refresh_token' => $tokens['refresh_token'], 'client_id' => (string) $client->getKey()])
            ->assertStatus(400)
            ->assertJsonPath('error', 'invalid_grant');

        $row = $this->onlyRefreshRow();
        $this->assertSame(McpAuditLog::RESULT_FAILED, $row->result);
        $this->assertSame('reason=refresh_token_invalid; http=400; error=invalid_grant', $row->detail);
    }

    public function test_a_resend_of_a_token_revoked_by_the_backend_is_recorded_as_refresh_token_revoked(): void
    {
        $client = $this->createClient();
        $tokens = $this->obtainTokens($client, self::SCOPES);
        $this->fakeBackend(['*/access/me' => Http::response(['message' => 'Unauthenticated.'], 401)]);
        $this->refresh(['refresh_token' => $tokens['refresh_token'], 'client_id' => (string) $client->getKey()])->assertStatus(400);

        $this->refresh(['refresh_token' => $tokens['refresh_token'], 'client_id' => (string) $client->getKey()])->assertStatus(400);

        $row = $this->lastRefreshRow();
        $this->assertSame(McpAuditLog::RESULT_FAILED, $row->result);
        $this->assertSame('reason=refresh_token_revoked; http=400; error=invalid_grant', $row->detail);
    }

    public function test_refresh_with_an_unknown_scope_is_recorded_as_invalid_scope(): void
    {
        $client = $this->createClient();
        $tokens = $this->obtainTokens($client, self::SCOPES);
        $this->fakeAccess();

        $this->refresh(['refresh_token' => $tokens['refresh_token'], 'client_id' => (string) $client->getKey(), 'scope' => 'no-such-scope'])
            ->assertStatus(400)
            ->assertJsonPath('error', 'invalid_scope');

        $row = $this->onlyRefreshRow();
        $this->assertSame(McpAuditLog::RESULT_FAILED, $row->result);
        $this->assertSame('reason=invalid_scope; http=400; error=invalid_scope', $row->detail);
    }

    public function test_audit_rows_never_contain_tokens_secrets_or_the_request_body(): void
    {
        $client = $this->createClient();
        $tokens = $this->obtainTokens($client, self::SCOPES, 'no-secret@example.com', 'backend-plain-token-secret');
        $this->fakeAccess();

        $refreshed = $this->refresh(['refresh_token' => $tokens['refresh_token'], 'client_id' => (string) $client->getKey()])->assertOk();
        $this->refresh(['refresh_token' => $tokens['refresh_token'], 'client_id' => (string) $client->getKey()])->assertStatus(400);
        $this->refresh(['refresh_token' => 'garbage-refresh-token-value', 'client_id' => '999999'])->assertStatus(401);

        $dump = json_encode(McpAuditLog::query()->where('tool_name', 'oauth/refresh')->get()->toArray());
        $this->assertNotFalse($dump);
        foreach ([$tokens['refresh_token'], $tokens['access_token'], $refreshed->json('access_token'), $refreshed->json('refresh_token'), 'backend-plain-token-secret', 'garbage-refresh-token-value'] as $secret) {
            $this->assertStringNotContainsString((string) $secret, $dump);
        }
        $this->assertCount(3, McpAuditLog::query()->where('tool_name', 'oauth/refresh')->get());
    }

    public function test_a_failure_to_record_the_audit_does_not_change_the_refresh_response(): void
    {
        $client = $this->createClient();
        $tokens = $this->obtainTokens($client, self::SCOPES);
        $this->fakeAccess();

        McpAuditLog::creating(fn () => throw new \RuntimeException('audit storage is down'));
        try {
            $refreshed = $this->refresh(['refresh_token' => $tokens['refresh_token'], 'client_id' => (string) $client->getKey()]);
        } finally {
            McpAuditLog::flushEventListeners();
        }

        $refreshed->assertOk();
        $this->assertNotNull($refreshed->json('access_token'));
        $this->assertNotNull($refreshed->json('refresh_token'));
        $this->assertSame(0, McpAuditLog::query()->where('tool_name', 'oauth/refresh')->count());
    }
}
