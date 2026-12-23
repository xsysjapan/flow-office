<?php

namespace Tests\Feature\Mcp;

use App\Mcp\Support\TokenRevoker;
use App\Models\McpAuditLog;
use App\Models\McpUser;
use App\Models\McpUserBackendToken;
use App\Models\PendingIntegrationRevocation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Http\Client\Request;
use Laravel\Passport\Passport;
use Tests\Concerns\DrivesOAuthFlow;
use Tests\TestCase;

/**
 * backendへの連携の失効通知(POST /integrations/mcp-link/revoke。changesets/20261223-integration-revocation-sync 決定4・5)。
 * 本文の契約、送信の時期(レスポンス後)、TokenRevokerの全経路、失敗時の再送待ち、再接続での旧連携の通知、
 * メールがログ・監査に出ないこと、を確かめる。テストのHTTP呼び出しは終了時(terminate)に通知を送る。
 */
class IntegrationRevocationNoticeTest extends TestCase
{
    use DrivesOAuthFlow, RefreshDatabase;

    private const NOTICE_URL = 'http://backend.test/api/integrations/mcp-link/revoke';

    private const SCOPES = ['attendance:self:read', 'attendance:self:clock'];

    private const ACCESS_OK = ['features' => ['attendance.clock', 'attendance.entry', 'attendance.timesheet'], 'permissions' => ['attendance.read', 'attendance.update'], 'token_scopes' => ['attendance:self:clock', 'attendance:self:read', 'profile:self:read']];

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeBackend(['*/integrations/mcp-link/revoke' => Http::response(null, 204)]);
    }

    /** @return Collection<int, Request> 通知の送信(POST)の一覧 */
    private function notices(): Collection
    {
        return Http::recorded(fn (Request $request) => $request->url() === self::NOTICE_URL)->map(fn ($pair) => $pair[0]);
    }

    private function link(string $email, ?string $integrationId): array
    {
        $client = $this->createClient(['https://'.md5($email).'.example/cb'], 'Client '.$email);
        $user = McpUser::query()->firstOrCreate(['email' => $email], ['display_name' => 'Taro']);
        $link = new McpUserBackendToken(['mcp_user_id' => $user->getKey(), 'passport_client_id' => (string) $client->getKey(), 'integration_id' => $integrationId]);
        $link->setPlainToken('plain-'.$email);
        $link->save();

        return [$user, $client];
    }

    // ---- 本文の契約・送信の時期 ----

    public function test_token_revoked_notice_has_the_contract_body_and_is_sent_after_the_response_not_before(): void
    {
        [$user, $client] = $this->link('taro@example.com', 'integration-1');

        app(TokenRevoker::class)->revoke($user->getKey(), (string) $client->getKey());

        // 失効の処理の中では送らない(レスポンス送出後のterminatingで送る)。
        $this->assertCount(0, $this->notices());
        $this->app->terminate();

        $notices = $this->notices();
        $this->assertCount(1, $notices);
        $request = $notices->first();
        $this->assertSame('POST', $request->method());
        $this->assertSame([TestCase::LINK_SHARED_SECRET], $request->header('X-Mcp-Link-Secret'));
        $this->assertSame([
            'integration_id' => 'integration-1',
            'reason' => 'token_revoked',
            'owner_email' => 'taro@example.com',
        ], $request->data());
        $this->assertSame(0, PendingIntegrationRevocation::query()->count());
    }

    public function test_a_null_integration_id_sends_nothing(): void
    {
        [$user, $client] = $this->link('nolink@example.com', null);

        app(TokenRevoker::class)->revoke($user->getKey(), (string) $client->getKey());
        $this->app->terminate();

        $this->assertCount(0, $this->notices());
        $this->assertSame(0, PendingIntegrationRevocation::query()->count());
    }

    // ---- TokenRevokerの全経路 ----

    public function test_a_tool_call_backend_401_sends_the_notice_and_the_revocation_holds(): void
    {
        $client = $this->createClient(['https://n401.example/cb'], 'N401');
        $tokens = $this->obtainTokens($client, self::SCOPES, 'n401@example.com', 'backend-n401');
        $this->fakeBackend([
            '*/access/me' => Http::response(self::ACCESS_OK, 200),
            '*/attendance/clock-in' => Http::response(['message' => 'Unauthenticated.'], 401),
        ]);

        $this->mcpCall($tokens['access_token'], ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'clock_in', 'arguments' => (object) []]])
            ->assertStatus(401);

        $notices = $this->notices();
        $this->assertCount(1, $notices);
        $this->assertSame('token_revoked', $notices->first()->data()['reason']);
        $this->assertSame('integ-'.$client->getKey(), $notices->first()->data()['integration_id']);
        $this->assertSame('n401@example.com', $notices->first()->data()['owner_email']);
        $this->assertSame(0, McpUserBackendToken::query()->where('passport_client_id', (string) $client->getKey())->count());
    }

    public function test_tools_list_backend_401_sends_the_notice_once(): void
    {
        $client = $this->createClient(['https://nlist.example/cb'], 'NList');
        $tokens = $this->obtainTokens($client, self::SCOPES, 'nlist@example.com', 'backend-nlist');
        $this->fakeBackend(['*/access/me' => Http::response(['message' => 'Unauthenticated.'], 401)]);

        $this->mcpCall($tokens['access_token'], ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertStatus(401);

        $this->assertCount(1, $this->notices());
    }

    public function test_refresh_with_a_rejected_backend_link_sends_the_notice(): void
    {
        $client = $this->createClient(['https://nrefresh.example/cb'], 'NRefresh');
        $tokens = $this->obtainTokens($client, self::SCOPES, 'nrefresh@example.com', 'backend-nrefresh');
        $this->fakeBackend(['*/access/me' => Http::response(['message' => 'Unauthenticated.'], 401)]);

        $this->postJson('/oauth/token', [
            'grant_type' => 'refresh_token',
            'refresh_token' => $tokens['refresh_token'],
            'client_id' => (string) $client->getKey(),
        ])->assertStatus(400);

        $this->assertCount(1, $this->notices());
        $this->assertSame('token_revoked', $this->notices()->first()->data()['reason']);
    }

    // ---- 失敗時の再送待ち ----

    public function test_a_successful_notice_leaves_no_pending_row(): void
    {
        [$user, $client] = $this->link('ok@example.com', 'integration-ok');

        app(TokenRevoker::class)->revoke($user->getKey(), (string) $client->getKey());
        $this->app->terminate();

        $this->assertSame(0, PendingIntegrationRevocation::query()->count());
    }

    public function test_failures_keep_a_pending_row_and_the_revocation_still_holds(): void
    {
        $cases = [
            ['status' => 503, 'last' => 503],
            ['status' => 429, 'last' => 429],
            ['status' => 404, 'last' => 404],
            ['status' => 401, 'last' => 401],
            ['status' => 'timeout', 'last' => null],
        ];

        foreach ($cases as $i => $case) {
            $email = "fail{$i}@example.com";
            [$user, $client] = $this->link($email, "integration-fail-{$i}");
            $this->fakeBackend(['*/integrations/mcp-link/revoke' => $case['status'] === 'timeout'
                ? function () { throw new ConnectionException('Operation timed out'); }
                : Http::response(['message' => 'x'], $case['status'])]);

            app(TokenRevoker::class)->revoke($user->getKey(), (string) $client->getKey());
            $this->app->terminate();

            $row = PendingIntegrationRevocation::query()->where('integration_id', "integration-fail-{$i}")->sole();
            $this->assertSame(1, $row->attempts, $email);
            $this->assertSame($case['last'], $row->last_status, $email);
            $this->assertSame($email, $row->owner_email);
            $this->assertSame(0, McpUserBackendToken::query()->where('mcp_user_id', $user->getKey())->count(), 'the local link is removed even when the notice fails');
        }
    }

    public function test_a_422_is_discarded_without_a_pending_row(): void
    {
        [$user, $client] = $this->link('rejected@example.com', 'integration-422');
        $this->fakeBackend(['*/integrations/mcp-link/revoke' => Http::response(['message' => 'invalid'], 422)]);

        app(TokenRevoker::class)->revoke($user->getKey(), (string) $client->getKey());
        $this->app->terminate();

        $this->assertCount(1, $this->notices());
        $this->assertSame(0, PendingIntegrationRevocation::query()->count());
    }

    public function test_a_missing_shared_secret_keeps_the_notice_for_retry_and_does_not_throw(): void
    {
        config(['mcp.link_shared_secret' => '']);
        [$user, $client] = $this->link('nosecret@example.com', 'integration-nosecret');

        app(TokenRevoker::class)->revoke($user->getKey(), (string) $client->getKey());
        $this->app->terminate();

        $this->assertCount(0, $this->notices());
        $this->assertSame(1, PendingIntegrationRevocation::query()->count());
    }

    // ---- 再接続での旧連携 ----

    public function test_reconnecting_notifies_the_previous_integration_as_replaced(): void
    {
        $client = $this->createClient(['https://replace.example/cb'], 'Replace');
        $user = McpUser::query()->create(['email' => 'taro@example.com', 'display_name' => 'Taro']);
        $old = new McpUserBackendToken(['mcp_user_id' => $user->getKey(), 'passport_client_id' => (string) $client->getKey(), 'integration_id' => 'integ-old']);
        $old->setPlainToken('old-token');
        $old->save();

        $this->fakeExchange(email: 'taro@example.com', integrationId: 'integ-new');
        $pkce = $this->pkce();
        $this->authorizeThroughApprovalPage($this->authorizeQuery($client, $pkce['challenge']));
        $this->app->terminate();

        $notices = $this->notices();
        $this->assertCount(1, $notices);
        $this->assertSame([
            'integration_id' => 'integ-old',
            'reason' => 'replaced',
            'owner_email' => 'taro@example.com',
            'replaced_by' => 'integ-new',
        ], $notices->first()->data());
        $this->assertSame('integ-new', McpUserBackendToken::query()->where('mcp_user_id', $user->getKey())->value('integration_id'));
    }

    public function test_reconnecting_with_the_same_integration_or_without_a_previous_row_sends_nothing(): void
    {
        $client = $this->createClient(['https://same.example/cb'], 'Same');
        $user = McpUser::query()->create(['email' => 'same@example.com', 'display_name' => 'Same']);
        $old = new McpUserBackendToken(['mcp_user_id' => $user->getKey(), 'passport_client_id' => (string) $client->getKey(), 'integration_id' => 'integ-same']);
        $old->setPlainToken('old-token');
        $old->save();

        $this->fakeExchange(email: 'same@example.com', integrationId: 'integ-same');
        $pkce = $this->pkce();
        $this->authorizeThroughApprovalPage($this->authorizeQuery($client, $pkce['challenge']));
        $this->app->terminate();
        $this->assertCount(0, $this->notices());

        // 旧行が無い初回の接続でも送らない。
        $fresh = $this->createClient(['https://fresh.example/cb'], 'Fresh');
        $this->fakeExchange(email: 'fresh@example.com', integrationId: 'integ-fresh');
        $pkce = $this->pkce();
        $this->authorizeThroughApprovalPage($this->authorizeQuery($fresh, $pkce['challenge']));
        $this->app->terminate();
        $this->assertCount(0, $this->notices());
    }

    // ---- メールがログ・監査に出ない ----

    public function test_the_owner_email_does_not_appear_in_logs_or_audit_rows(): void
    {
        $logFile = sys_get_temp_dir().'/mcp-notice-'.uniqid().'.log';
        config(['logging.default' => 'single', 'logging.channels.single.path' => $logFile, 'logging.channels.single.level' => 'debug']);
        app('log')->forgetChannel('single');

        try {
            $email = 'secret.person@example.com';
            [$user, $client] = $this->link($email, 'integration-log');
            $this->fakeBackend(['*/integrations/mcp-link/revoke' => function () { throw new ConnectionException('Operation timed out'); }]);

            app(TokenRevoker::class)->revoke($user->getKey(), (string) $client->getKey());
            $this->app->terminate();

            // 本文(再送待ち)には入るが、ログ・監査・例外メッセージには出ない。
            $dump = (string) @file_get_contents($logFile).json_encode(McpAuditLog::query()->get()->toArray());
            $this->assertStringNotContainsString($email, $dump);
            $this->assertSame(1, PendingIntegrationRevocation::query()->count());
        } finally {
            @unlink($logFile);
        }
    }
}
