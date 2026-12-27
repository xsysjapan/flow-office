<?php

namespace Tests\Feature\Oauth;

use App\Models\McpAuditLog;
use App\Models\McpUserBackendToken;
use App\Models\OauthRefreshAttempt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;
use Tests\Concerns\DrivesOAuthFlow;
use Tests\TestCase;

/**
 * リフレッシュ要求1回につき1行の詳細な記録(oauth_refresh_attempts・調査用)の確認
 * (docs/changesets/20261227-refresh-attempt-log の受け入れ条件 1〜8)。
 * 理由コードの正は RefreshAuditTest(mcp_audit_logs)。ここでは詳細な列の値と、秘密が残らないことを確かめる。
 */
class RefreshAttemptLogTest extends TestCase
{
    use DrivesOAuthFlow, RefreshDatabase;

    private const SCOPES = ['attendance:self:read', 'attendance:self:clock'];

    private const UA = 'RefreshAttemptLogTest/1.0';

    private function refresh(array $body, array $headers = []): TestResponse
    {
        return $this->withHeaders(['User-Agent' => self::UA, ...$headers])
            ->postJson('/oauth/token', ['grant_type' => 'refresh_token', ...$body]);
    }

    private function onlyAttempt(): OauthRefreshAttempt
    {
        $rows = OauthRefreshAttempt::query()->orderBy('id')->get();
        $this->assertCount(1, $rows, 'oauth_refresh_attempts の行は1行のはず');

        return $rows[0];
    }

    /** @return \Illuminate\Database\Eloquent\Collection<int, OauthRefreshAttempt> */
    private function attempts()
    {
        return OauthRefreshAttempt::query()->orderBy('id')->get();
    }

    public function test_a_successful_refresh_records_one_row_with_timing_generation_and_request_fields(): void
    {
        $client = $this->createClient(['https://attempt-ok.example/cb'], 'Attempt ok');
        $tokens = $this->obtainTokens($client, self::SCOPES, 'attempt-ok@example.com', 'backend-plain-token-ok');
        $this->fakeAccess();

        $this->refresh(
            ['refresh_token' => $tokens['refresh_token'], 'client_id' => (string) $client->getKey()],
            ['X-Forwarded-For' => '203.0.113.7, 10.0.0.1', 'Connection' => 'keep-alive'],
        )->assertOk();

        $row = $this->onlyAttempt();
        $audit = McpAuditLog::query()->where('tool_name', 'oauth/refresh')->sole();

        $this->assertSame($audit->request_id, $row->request_id, 'request_id は mcp_audit_logs と同じ値');
        $this->assertSame('success', $row->outcome);
        $this->assertNull($row->reason);
        $this->assertSame(200, (int) $row->http_status);
        $this->assertSame((string) $client->getKey(), $row->client_id);
        $this->assertSame($audit->mcp_user_id, $row->mcp_user_id);

        // 時刻は datetime(3) の形式(ミリ秒まで)。受信は完了より前。
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{3}$/', (string) $row->received_at);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{3}$/', (string) $row->finished_at);
        $this->assertLessThanOrEqual(0, strcmp((string) $row->received_at, (string) $row->finished_at));
        $this->assertIsInt($row->duration_ms);
        $this->assertGreaterThanOrEqual(0, $row->duration_ms);

        // 初代のトークン(系列の先頭)は世代0。印は16桁。
        $this->assertSame(16, strlen((string) $row->token_ref));
        $this->assertSame(16, strlen((string) $row->new_token_ref));
        $this->assertSame(0, (int) $row->generation);
        $this->assertNotNull($row->family_id);
        $this->assertSame('active', $row->presented_state);
        $this->assertNull($row->seconds_since_used);
        $this->assertSame(0, (int) $row->inflight_same_token);

        // backendの確認は行ったので所要が入る。
        $this->assertIsInt($row->backend_check_ms);

        $this->assertSame('127.0.0.1', $row->remote_ip);
        $this->assertSame('203.0.113.7', $row->forwarded_for);
        $this->assertSame(self::UA, $row->user_agent);
        $this->assertSame('keep-alive', $row->connection_header);
        $this->assertNotNull($row->http_protocol);
    }

    public function test_the_same_refresh_token_presented_twice_has_the_same_token_ref_and_the_reuse_is_recorded_as_rotated(): void
    {
        $client = $this->createClient();
        $tokens = $this->obtainTokens($client, self::SCOPES);
        $this->fakeAccess();
        $body = ['refresh_token' => $tokens['refresh_token'], 'client_id' => (string) $client->getKey()];

        $this->refresh($body)->assertOk();
        $this->refresh($body)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

        [$a, $b] = $this->attempts()->all();

        $this->assertSame($a->token_ref, $b->token_ref, '同じトークンの2回目の token_ref は1回目と一致する');
        $this->assertNotNull($a->new_token_ref, '1回目の成功は後継の印を残す');

        // 2回目は再利用の検知。提示された行は使用済み(rotated)で、使ってからの秒数が入る。
        $this->assertSame('revoked', $b->outcome);
        $this->assertSame('refresh_token_reuse_detected', $b->reason);
        $this->assertSame('rotated', $b->presented_state);
        $this->assertNotNull($b->seconds_since_used);
        $this->assertGreaterThanOrEqual(0.0, (float) $b->seconds_since_used);
        $this->assertNull($b->new_token_ref);
        $this->assertSame($a->family_id, $b->family_id);
    }

    public function test_a_later_refresh_with_the_new_token_links_to_the_previous_new_token_ref_and_counts_generations(): void
    {
        $client = $this->createClient();
        $tokens = $this->obtainTokens($client, self::SCOPES);
        $this->fakeAccess();

        $first = $this->refresh(['refresh_token' => $tokens['refresh_token'], 'client_id' => (string) $client->getKey()])->assertOk();
        $this->refresh(['refresh_token' => $first->json('refresh_token'), 'client_id' => (string) $client->getKey()])->assertOk();

        [$a, $b] = $this->attempts()->all();

        $this->assertSame($a->new_token_ref, $b->token_ref, '後継のIDの印は、次の要求で提示された印と一致する');
        $this->assertSame(0, (int) $a->generation);
        $this->assertSame(1, (int) $b->generation);
        $this->assertSame($a->family_id, $b->family_id);
        $this->assertSame('active', $b->presented_state);
    }

    public function test_a_failed_refresh_is_recorded_with_the_same_reason_as_the_audit_log(): void
    {
        $client = $this->createClient();
        $tokens = $this->obtainTokens($client, self::SCOPES);
        $this->fakeBackend(['*/access/me' => Http::response(['message' => 'Unauthenticated.'], 401)]);

        $this->refresh(['refresh_token' => $tokens['refresh_token'], 'client_id' => (string) $client->getKey()])->assertStatus(400);

        $row = $this->onlyAttempt();
        $audit = McpAuditLog::query()->where('tool_name', 'oauth/refresh')->where('result', McpAuditLog::RESULT_FAILED)->sole();

        $this->assertSame('failed', $row->outcome);
        $this->assertSame('backend_check_failed', $row->reason);
        $this->assertSame($audit->request_id, $row->request_id);
        $this->assertSame(400, (int) $row->http_status);
        $this->assertIsInt($row->backend_check_ms, 'backendの確認で失敗したときは所要が入る');
        $this->assertSame('active', $row->presented_state);
    }

    public function test_an_unknown_client_is_recorded_without_a_user_or_family(): void
    {
        $client = $this->createClient();
        $tokens = $this->obtainTokens($client, self::SCOPES);

        $this->refresh(['refresh_token' => $tokens['refresh_token'], 'client_id' => '999999'])->assertStatus(401);

        $row = $this->onlyAttempt();
        $this->assertSame('failed', $row->outcome);
        $this->assertSame('invalid_client_not_found', $row->reason);
        $this->assertSame(401, (int) $row->http_status);
        $this->assertSame('999999', $row->client_id);
        $this->assertNull($row->mcp_user_id);
        $this->assertNull($row->token_ref, 'リフレッシュトークンを読めなかったので印は無い');
        $this->assertNull($row->backend_check_ms);
    }

    public function test_an_expired_refresh_token_is_recorded_as_expired(): void
    {
        $client = $this->createClient();
        $past = new \DateInterval('P1D');
        $past->invert = 1;
        Passport::refreshTokensExpireIn($past);
        $this->app->forgetInstance(\League\OAuth2\Server\AuthorizationServer::class);
        $tokens = $this->obtainTokens($client, self::SCOPES);
        Passport::refreshTokensExpireIn(\Carbon\CarbonInterval::days(30));
        $this->app->forgetInstance(\League\OAuth2\Server\AuthorizationServer::class);

        $this->refresh(['refresh_token' => $tokens['refresh_token'], 'client_id' => (string) $client->getKey()])->assertStatus(400);

        $row = $this->onlyAttempt();
        $this->assertSame('refresh_token_expired', $row->reason);
        $this->assertSame('expired', $row->presented_state);
        $this->assertNotNull($row->token_ref);
    }

    public function test_the_backend_check_time_is_recorded_even_when_the_link_row_is_missing(): void
    {
        $client = $this->createClient();
        $tokens = $this->obtainTokens($client, self::SCOPES);
        McpUserBackendToken::query()->where('passport_client_id', (string) $client->getKey())->delete();

        $this->refresh(['refresh_token' => $tokens['refresh_token'], 'client_id' => (string) $client->getKey()])->assertStatus(400);

        $row = $this->onlyAttempt();
        $this->assertSame('backend_link_missing', $row->reason);
        $this->assertIsInt($row->backend_check_ms, '確認(BackendLinkChecker)は呼ばれ、行の無さで即座に返るので所要は入る');
        $this->assertGreaterThanOrEqual(0, $row->backend_check_ms);
    }

    public function test_the_number_of_same_token_requests_in_flight_is_recorded_when_the_cache_has_them(): void
    {
        $client = $this->createClient();
        $tokens = $this->obtainTokens($client, self::SCOPES);
        $this->fakeAccess();
        $body = ['refresh_token' => $tokens['refresh_token'], 'client_id' => (string) $client->getKey()];

        $this->refresh($body)->assertOk();
        $tokenRef = $this->onlyAttempt()->token_ref;

        // 同じトークンの処理中の要求が2件ある状態を再現する(同時要求そのものは確かめられない。SQLite・テストでは順次実行)。
        Cache::put('refresh-inflight:'.$tokenRef, 2, 60);
        $this->refresh($body)->assertStatus(400);

        $second = $this->attempts()->last();
        $this->assertSame(2, (int) $second->inflight_same_token, '受信時の件数(自分を数える前)');
        $this->assertSame(2, Cache::get('refresh-inflight:'.$tokenRef), '完了時に自分の分を減らして元に戻す');
    }

    public function test_no_column_contains_a_token_a_secret_or_the_request_body(): void
    {
        // 機密クライアントで client_secret を送る(公開クライアントに client_secret を送ると invalid_client になるため。
        // docs/changesets/20261227-oauth-client-auth-method 決定事項3)。
        $created = app(ClientRepository::class)->createAuthorizationCodeGrantClient('Confidential attempt', ['https://confidential-attempt.example/cb'], confidential: true, enableDeviceFlow: false);
        $clientSecret = (string) $created->plainSecret;
        $client = $created->refresh();

        $this->fakeExchange(email: 'attempt-secret@example.com', scopes: ['profile:self:read', ...self::SCOPES], token: 'backend-plain-token-attempt-secret', integrationId: 'integ-attempt');
        $this->linkedTokenScopes = array_values(array_unique(['profile:self:read', ...self::SCOPES]));
        $pkce = $this->pkce();
        $params = $this->redirectParams($this->authorizeThroughApprovalPage($this->authorizeQuery($client, $pkce['challenge'])));
        $issued = $this->exchangeCode($client, $params['code'], $pkce['verifier'], ['client_secret' => $clientSecret])->assertOk();
        $tokens = ['access_token' => $issued->json('access_token'), 'refresh_token' => $issued->json('refresh_token')];
        $this->fakeAccess();

        $refreshed = $this->refresh(['refresh_token' => $tokens['refresh_token'], 'client_id' => (string) $client->getKey(), 'client_secret' => $clientSecret])->assertOk();
        // 機密クライアントは入れ替えないので、同じリフレッシュトークンの2回目も成功する。
        $this->refresh(['refresh_token' => $tokens['refresh_token'], 'client_id' => (string) $client->getKey(), 'client_secret' => $clientSecret])->assertOk();
        $this->refresh(['refresh_token' => 'garbage-refresh-token-attempt', 'client_id' => '999999'])->assertStatus(401);

        $dump = json_encode(OauthRefreshAttempt::query()->get()->toArray(), JSON_UNESCAPED_UNICODE);
        $this->assertNotFalse($dump);
        $this->assertCount(3, OauthRefreshAttempt::query()->get());
        foreach ([
            $tokens['refresh_token'],
            $tokens['access_token'],
            $refreshed->json('access_token'),
            $refreshed->json('refresh_token'),
            'backend-plain-token-attempt-secret',
            'client-secret-attempt-value',
            'garbage-refresh-token-attempt',
        ] as $secret) {
            $this->assertStringNotContainsString((string) $secret, $dump);
        }
    }

    public function test_a_failure_to_record_the_attempt_does_not_change_the_refresh_response(): void
    {
        $client = $this->createClient();
        $tokens = $this->obtainTokens($client, self::SCOPES);
        $this->fakeAccess();

        OauthRefreshAttempt::creating(fn () => throw new \RuntimeException('attempt storage is down'));
        try {
            $refreshed = $this->refresh(['refresh_token' => $tokens['refresh_token'], 'client_id' => (string) $client->getKey()]);
        } finally {
            OauthRefreshAttempt::flushEventListeners();
        }

        $refreshed->assertOk();
        $this->assertNotNull($refreshed->json('access_token'));
        $this->assertNotNull($refreshed->json('refresh_token'));
        $this->assertSame(0, OauthRefreshAttempt::query()->count());
        $this->assertSame(1, McpAuditLog::query()->where('tool_name', 'oauth/refresh')->count(), '監査の行は従来どおり残る');
    }

    public function test_a_missing_table_does_not_change_the_refresh_response(): void
    {
        $client = $this->createClient();
        $tokens = $this->obtainTokens($client, self::SCOPES);
        $this->fakeAccess();

        Schema::drop('oauth_refresh_attempts');

        $this->refresh(['refresh_token' => $tokens['refresh_token'], 'client_id' => (string) $client->getKey()])
            ->assertOk()
            ->assertJsonStructure(['access_token', 'refresh_token']);
    }

    public function test_the_attempt_table_has_no_foreign_keys(): void
    {
        $this->assertSame([], Schema::getForeignKeys('oauth_refresh_attempts'));
    }
}
