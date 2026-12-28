<?php

namespace Tests\Feature\Integration;

use App\Console\AdminCommandRegistry;
use App\Domain\EventSourcing\Rebuild\ReadModelTableLister;
use App\Models\ApplicationIntegration;
use App\Models\IntegrationClientType;
use App\Models\IntegrationScopeType;
use App\Models\McpLinkCode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsMcpLinkRequests;
use Tests\TestCase;

/**
 * UC-I004: AIクライアントのMCP連携(承認ページ→ワンタイムコード→交換)。
 * docs/changesets/20261220-ai-connector-mcp/spec.md のインターフェース契約。
 */
class McpLinkTest extends TestCase
{
    use BuildsMcpLinkRequests;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureMcpLink();
    }

    /**
     * @param  array<int, string>  $scopes
     * @return array{code: string, nonce: string, integration_id: string}
     */
    private function authorizeAs(User $user, array $scopes, array $claims = []): array
    {
        $nonce = $claims['nonce'] ?? $this->mcpNonce();
        $response = $this->actingAs($user)->postJson('/api/users/me/integrations/mcp-link-codes', [
            'request' => $this->mcpLinkRequest($claims),
            'scopes' => $scopes,
        ])->assertCreated();

        return [
            'code' => $this->codeFromRedirect($response->json('data.redirect_url')),
            'nonce' => $nonce,
            'integration_id' => McpLinkCode::query()->where('nonce', $nonce)->firstOrFail()->integration_id,
        ];
    }

    private function exchange(string $code, string $nonce, ?string $replace = null, ?string $secret = self::MCP_SHARED_SECRET)
    {
        $headers = $secret === null ? [] : ['X-Mcp-Link-Secret' => $secret];

        return $this->postJson('/api/integrations/mcp-link/exchange', [
            'code' => $code, 'nonce' => $nonce, 'replace_integration_id' => $replace,
        ], $headers);
    }

    private function registeredEventCount(): int
    {
        return DB::table('stored_events')->where('event_class', 'application_integration.registered')->count();
    }

    public function test_request_info_is_returned_for_the_approval_page(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->getJson('/api/users/me/integrations/mcp-link-requests?request='.urlencode($this->mcpLinkRequest()))
            ->assertOk();

        $data = $response->json('data');
        $this->assertSame('Claude', $data['client_name']);
        $this->assertTrue($data['client_state']['trusted']);
        $this->assertSame('pre_registered', $data['client_state']['trust_basis']);
        $this->assertTrue($data['is_client_trusted']);
        $this->assertFalse($data['is_client_blocked']);
        $this->assertArrayNotHasKey('verified', $data);
        $this->assertArrayNotHasKey('certified_by_org', $data);
        $this->assertSame('claude.ai', $data['redirect_host']);
        $this->assertSame(self::MCP_CALLBACK.'?error=access_denied&nonce='.$this->mcpNonce(), $data['cancel_url']);
        $profile = collect($data['scopes'])->firstWhere('key', 'profile:self:read');
        $this->assertTrue($profile['required']);
        $this->assertFalse($profile['write']);
        $this->assertTrue(collect($data['scopes'])->firstWhere('key', 'attendance:self:clock')['write']);
        $this->assertFalse(collect($data['scopes'])->firstWhere('key', 'attendance:self:read')['required']);
        $this->assertNotSame('attendance:self:read', collect($data['scopes'])->firstWhere('key', 'attendance:self:read')['label']);
    }

    public function test_request_info_rejects_invalid_signature_and_disallowed_callback(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->getJson('/api/users/me/integrations/mcp-link-requests?request='.urlencode($this->mcpLinkRequest([], 'wrong-key-0123456789abcdef0123456789')))
            ->assertStatus(422);
        $this->actingAs($user)->getJson('/api/users/me/integrations/mcp-link-requests?request='.urlencode($this->mcpLinkRequest(['callback' => 'https://evil.example.test/cb'])))
            ->assertStatus(422);
    }

    public function test_approval_issues_a_code_and_exchange_returns_the_token_once(): void
    {
        $user = User::factory()->create(['email' => 'taro@example.test', 'name' => '山田 太郎']);
        $scopes = [IntegrationScopeType::PROFILE_SELF_READ, IntegrationScopeType::ATTENDANCE_SELF_READ, IntegrationScopeType::ATTENDANCE_SELF_CLOCK];

        $authorized = $this->authorizeAs($user, $scopes);

        // 承認で連携が1回だけ記録される(原則16)。操作経路はmcp。
        $this->assertSame(1, $this->registeredEventCount());
        $event = DB::table('stored_events')->where('event_class', 'application_integration.registered')->first();
        $payload = json_decode($event->event_properties, true);
        $this->assertSame('mcp', $payload['operationRoute']);
        $this->assertSame($user->id, $payload['registeredByUserId']);
        $this->assertSame(IntegrationClientType::MCP_CLIENT, $payload['clientType']);

        $integration = ApplicationIntegration::query()->findOrFail($authorized['integration_id']);
        $this->assertSame(IntegrationClientType::MCP_CLIENT, $integration->client_type);
        $this->assertSame('Claude', $integration->client_name);
        $this->assertNull($integration->purpose);
        $this->assertSame($user->id, $integration->owner_user_id);

        // コードはハッシュで保存し、トークンは暗号化されている。
        $row = McpLinkCode::query()->firstOrFail();
        $this->assertSame(hash('sha256', $authorized['code']), $row->code_hash);
        $this->assertSame(64, strlen($authorized['code']));
        $this->assertNotNull($row->encrypted_token);
        $this->assertNull($row->used_at);

        $response = $this->exchange($authorized['code'], $authorized['nonce'])->assertOk();
        $data = $response->json('data');
        $this->assertSame($authorized['integration_id'], $data['integration_id']);
        $this->assertSame('taro@example.test', $data['email']);
        $this->assertSame('山田 太郎', $data['name']);
        $this->assertEqualsCanonicalizing($scopes, $data['granted_scopes']);
        $this->assertNotEmpty($data['token']);

        $row->refresh();
        $this->assertNull($row->encrypted_token);
        $this->assertNotNull($row->used_at);
        $this->assertSame(1, $this->registeredEventCount());

        // 発行されたトークンで連携のスコープ内のAPIを呼べる。
        $this->app['auth']->forgetGuards();
        $this->withToken($data['token'])->getJson('/api/auth/me')->assertOk();
    }

    public function test_the_issued_token_stops_working_after_the_integration_is_revoked(): void
    {
        $user = User::factory()->create();
        $authorized = $this->authorizeAs($user, [IntegrationScopeType::PROFILE_SELF_READ]);
        $token = $this->exchange($authorized['code'], $authorized['nonce'])->assertOk()->json('data.token');

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/auth/me')->assertOk();

        $this->app['auth']->forgetGuards();
        $this->actingAs($user)->postJson("/api/users/me/integrations/{$authorized['integration_id']}/revoke")->assertOk();

        $this->app['auth']->forgetGuards();
        $this->flushHeaders()->withToken($token)->getJson('/api/auth/me')->assertUnauthorized();
    }

    public function test_exchange_rejects_reuse_and_the_second_concurrent_exchange_fails(): void
    {
        $user = User::factory()->create();
        $authorized = $this->authorizeAs($user, [IntegrationScopeType::PROFILE_SELF_READ]);

        $this->exchange($authorized['code'], $authorized['nonce'])->assertOk();
        $this->exchange($authorized['code'], $authorized['nonce'])->assertStatus(422);
    }

    public function test_exchange_rejects_an_atomically_consumed_code_even_if_it_was_read_before(): void
    {
        $user = User::factory()->create();
        $authorized = $this->authorizeAs($user, [IntegrationScopeType::PROFILE_SELF_READ]);

        // 並行して別の交換が先にコードを消費した状態(used_atが入った)では、条件付き更新が通らず422になる。
        McpLinkCode::query()->update(['used_at' => now()]);

        $this->exchange($authorized['code'], $authorized['nonce'])->assertStatus(422);
        $this->assertNotNull(McpLinkCode::query()->first()->encrypted_token);
    }

    public function test_exchange_rejects_an_expired_code(): void
    {
        $user = User::factory()->create();
        $authorized = $this->authorizeAs($user, [IntegrationScopeType::PROFILE_SELF_READ]);

        $this->travel(3)->minutes();

        $this->exchange($authorized['code'], $authorized['nonce'])->assertStatus(422);
    }

    public function test_exchange_rejects_a_nonce_mismatch_without_consuming_the_code(): void
    {
        $user = User::factory()->create();
        $authorized = $this->authorizeAs($user, [IntegrationScopeType::PROFILE_SELF_READ]);

        $this->exchange($authorized['code'], $this->mcpNonce('z'))->assertStatus(422);
        $this->assertNull(McpLinkCode::query()->first()->used_at);

        $this->exchange($authorized['code'], $authorized['nonce'])->assertOk();
    }

    public function test_exchange_rejects_an_unknown_code(): void
    {
        $this->exchange(str_repeat('x', 64), $this->mcpNonce())->assertStatus(422);
    }

    public function test_exchange_requires_the_shared_secret(): void
    {
        $user = User::factory()->create();
        $authorized = $this->authorizeAs($user, [IntegrationScopeType::PROFILE_SELF_READ]);

        $this->exchange($authorized['code'], $authorized['nonce'], null, 'wrong-secret')->assertUnauthorized();
        $this->exchange($authorized['code'], $authorized['nonce'], null, null)->assertUnauthorized();
        // 通常のログインセッションでは代替できない。
        $this->actingAs($user)->postJson('/api/integrations/mcp-link/exchange', ['code' => $authorized['code'], 'nonce' => $authorized['nonce']])
            ->assertUnauthorized();

        config(['mcp_link.shared_secret' => '']);
        $this->exchange($authorized['code'], $authorized['nonce'], null, '')->assertUnauthorized();

        $this->assertNull(McpLinkCode::query()->first()->used_at);
    }

    public function test_invalid_requests_are_rejected_and_create_no_integration(): void
    {
        $user = User::factory()->create();
        $scopes = [IntegrationScopeType::PROFILE_SELF_READ];
        $cases = [
            'alg none' => ['request' => $this->noneRequest()],
            'expired' => ['request' => $this->mcpLinkRequest(['exp' => time() - 10])],
            'callback not allowed' => ['request' => $this->mcpLinkRequest(['callback' => self::MCP_CALLBACK.'/x'])],
            'bad signature' => ['request' => $this->mcpLinkRequest([], 'wrong-key-0123456789abcdef0123456789')],
        ];

        foreach ($cases as $name => $case) {
            $this->actingAs($user)->postJson('/api/users/me/integrations/mcp-link-codes', ['request' => $case['request'], 'scopes' => $scopes])
                ->assertStatus(422, $name);
        }

        $this->assertSame(0, ApplicationIntegration::query()->count());
        $this->assertSame(0, McpLinkCode::query()->count());
        $this->assertSame(0, $this->registeredEventCount());
    }

    public function test_nonce_cannot_be_reused(): void
    {
        $user = User::factory()->create();
        $this->authorizeAs($user, [IntegrationScopeType::PROFILE_SELF_READ]);

        $this->actingAs($user)->postJson('/api/users/me/integrations/mcp-link-codes', [
            'request' => $this->mcpLinkRequest(),
            'scopes' => [IntegrationScopeType::PROFILE_SELF_READ],
        ])->assertStatus(422);

        $this->assertSame(1, $this->registeredEventCount());
        $this->assertSame(1, ApplicationIntegration::query()->count());
    }

    public function test_scope_violations_are_rejected_with_422(): void
    {
        $user = User::factory()->create();
        $post = fn (array $scopes, array $claims = []) => $this->actingAs($user)->postJson('/api/users/me/integrations/mcp-link-codes', [
            'request' => $this->mcpLinkRequest($claims),
            'scopes' => $scopes,
        ]);

        // claimsの範囲外のスコープ
        $post([IntegrationScopeType::PROFILE_SELF_READ, IntegrationScopeType::ATTENDANCE_SELF_UPDATE])->assertStatus(422)->assertJsonValidationErrors('scopes');
        // profile:self:readが無い
        $post([IntegrationScopeType::ATTENDANCE_SELF_READ])->assertStatus(422)->assertJsonValidationErrors('scopes');
        // 未知のスコープ
        $post([IntegrationScopeType::PROFILE_SELF_READ, 'admin:everything'], ['scopes' => [IntegrationScopeType::PROFILE_SELF_READ, 'admin:everything']])
            ->assertStatus(422)->assertJsonValidationErrors('scopes');

        $this->assertSame(0, $this->registeredEventCount());
    }

    public function test_unverified_client_cannot_be_granted_write_scopes(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson('/api/users/me/integrations/mcp-link-codes', [
            'request' => $this->mcpLinkRequest(['verified' => false]),
            'scopes' => [IntegrationScopeType::PROFILE_SELF_READ, IntegrationScopeType::ATTENDANCE_SELF_CLOCK],
        ])->assertStatus(422)->assertJsonValidationErrors('scopes');

        $this->assertSame(0, $this->registeredEventCount());

        // 参照系だけなら未検証でも許可できる。
        $this->actingAs($user)->postJson('/api/users/me/integrations/mcp-link-codes', [
            'request' => $this->mcpLinkRequest(['verified' => false]),
            'scopes' => [IntegrationScopeType::PROFILE_SELF_READ, IntegrationScopeType::ATTENDANCE_SELF_READ],
        ])->assertCreated();
    }

    public function test_scopes_outside_the_users_own_permissions_are_rejected(): void
    {
        // 役割の無いユーザー(Sanctum::actingAsは社員の基本ロールを付与しない)は、勤怠のPermissionを持たない。
        $user = User::factory()->create();
        Sanctum::actingAs($user, ['*']);

        $this->postJson('/api/users/me/integrations/mcp-link-codes', [
            'request' => $this->mcpLinkRequest(),
            'scopes' => [IntegrationScopeType::PROFILE_SELF_READ, IntegrationScopeType::ATTENDANCE_SELF_CLOCK],
        ])->assertStatus(422)->assertJsonValidationErrors('scopes');

        $this->postJson('/api/users/me/integrations/mcp-link-codes', [
            'request' => $this->mcpLinkRequest(),
            'scopes' => [IntegrationScopeType::PROFILE_SELF_READ, IntegrationScopeType::LEAVE_SELF_READ],
        ])->assertCreated();
    }

    public function test_an_integration_token_cannot_call_the_approval_api(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user, [IntegrationScopeType::PROFILE_SELF_READ]);

        $this->postJson('/api/users/me/integrations/mcp-link-codes', [
            'request' => $this->mcpLinkRequest(),
            'scopes' => [IntegrationScopeType::PROFILE_SELF_READ],
        ])->assertForbidden();
    }

    public function test_replace_integration_id_revokes_the_old_integration_of_the_same_user(): void
    {
        $user = User::factory()->create();
        $old = $this->authorizeAs($user, [IntegrationScopeType::PROFILE_SELF_READ], ['nonce' => $this->mcpNonce('1')]);
        $oldToken = $this->exchange($old['code'], $old['nonce'])->assertOk()->json('data.token');
        $new = $this->authorizeAs($user, [IntegrationScopeType::PROFILE_SELF_READ], ['nonce' => $this->mcpNonce('2')]);

        $this->exchange($new['code'], $new['nonce'], $old['integration_id'])->assertOk();

        $this->assertSame('revoked', ApplicationIntegration::query()->findOrFail($old['integration_id'])->status);
        $this->assertSame('active', ApplicationIntegration::query()->findOrFail($new['integration_id'])->status);
        $this->assertNull(PersonalAccessToken::findToken($oldToken));
        $this->assertSame(1, DB::table('stored_events')->where('event_class', 'application_integration.revoked')->count());
    }

    public function test_replace_integration_id_of_another_user_is_rejected(): void
    {
        $other = User::factory()->create();
        $otherIntegration = $this->authorizeAs($other, [IntegrationScopeType::PROFILE_SELF_READ], ['nonce' => $this->mcpNonce('1')]);
        $this->exchange($otherIntegration['code'], $otherIntegration['nonce'])->assertOk();

        $user = User::factory()->create();
        $mine = $this->authorizeAs($user, [IntegrationScopeType::PROFILE_SELF_READ], ['nonce' => $this->mcpNonce('2')]);

        $this->exchange($mine['code'], $mine['nonce'], $otherIntegration['integration_id'])->assertStatus(422);

        $this->assertSame('active', ApplicationIntegration::query()->findOrFail($otherIntegration['integration_id'])->status);
        // 拒否された場合、コードは消費されない。
        $this->assertNull(McpLinkCode::query()->where('nonce', $mine['nonce'])->first()->used_at);
    }

    public function test_prune_revokes_unlinked_integrations_after_the_code_expires(): void
    {
        $user = User::factory()->create();
        $unlinked = $this->authorizeAs($user, [IntegrationScopeType::PROFILE_SELF_READ], ['nonce' => $this->mcpNonce('1')]);
        $linked = $this->authorizeAs($user, [IntegrationScopeType::PROFILE_SELF_READ], ['nonce' => $this->mcpNonce('2')]);
        $this->exchange($linked['code'], $linked['nonce'])->assertOk();

        // 期限内は何もしない。
        Artisan::call('integrations:prune-unlinked-mcp');
        $this->assertSame('active', ApplicationIntegration::query()->findOrFail($unlinked['integration_id'])->status);

        $this->travel(3)->minutes();
        Artisan::call('integrations:prune-unlinked-mcp');

        $this->assertSame('revoked', ApplicationIntegration::query()->findOrFail($unlinked['integration_id'])->status);
        $this->assertSame('active', ApplicationIntegration::query()->findOrFail($linked['integration_id'])->status);
        $this->assertNull(McpLinkCode::query()->where('nonce', $unlinked['nonce'])->first());
        $this->assertNotNull(McpLinkCode::query()->where('nonce', $linked['nonce'])->first());
        $this->assertSame(1, DB::table('stored_events')->where('event_class', 'application_integration.revoked')->count());
    }

    public function test_revoke_all_mcp_dry_run_changes_nothing_and_execution_revokes_only_mcp_integrations(): void
    {
        $user = User::factory()->create();
        $mcp = $this->authorizeAs($user, [IntegrationScopeType::PROFILE_SELF_READ]);
        $this->exchange($mcp['code'], $mcp['nonce'])->assertOk();
        $manual = $this->actingAs($user)->postJson('/api/users/me/integrations', [
            'client_type' => IntegrationClientType::API_CLIENT,
            'client_name' => '個別アプリ',
            'scopes' => [IntegrationScopeType::SCHEDULE_SELF_READ],
        ])->assertCreated()->json('integration.id');
        $tokensBefore = PersonalAccessToken::query()->count();

        Artisan::call('integrations:revoke-all-mcp', ['--dry-run' => true]);

        $this->assertSame($tokensBefore, PersonalAccessToken::query()->count());
        $this->assertSame('active', ApplicationIntegration::query()->findOrFail($mcp['integration_id'])->status);
        $this->assertSame(0, DB::table('stored_events')->where('event_class', 'application_integration.revoked')->count());

        Artisan::call('integrations:revoke-all-mcp');

        $this->assertSame('revoked', ApplicationIntegration::query()->findOrFail($mcp['integration_id'])->status);
        $this->assertSame('active', ApplicationIntegration::query()->findOrFail($manual)->status);
        $this->assertSame($tokensBefore - 1, PersonalAccessToken::query()->count());
        $this->assertSame(1, DB::table('stored_events')->where('event_class', 'application_integration.revoked')->count());
    }

    public function test_mcp_link_codes_is_not_a_read_model_table(): void
    {
        // 認証手続きの保持領域は、ReadModelの作り直し(空にして再生)の対象にしない。
        $this->assertArrayNotHasKey('mcp_link_codes', (new ReadModelTableLister)->tables(app_path('Domain')));
    }

    public function test_revoke_all_mcp_is_registered_as_an_admin_executable_command(): void
    {
        $registry = app(AdminCommandRegistry::class)->all();

        $this->assertArrayHasKey('integrations:revoke-all-mcp', $registry);
        $this->assertArrayNotHasKey('integrations:prune-unlinked-mcp', $registry);
    }

    public function test_integration_list_includes_mcp_integrations_with_the_tokens_last_used_at(): void
    {
        $user = User::factory()->create();
        $authorized = $this->authorizeAs($user, [IntegrationScopeType::PROFILE_SELF_READ]);
        $token = $this->exchange($authorized['code'], $authorized['nonce'])->assertOk()->json('data.token');

        $row = fn () => collect($this->actingAs($user)->getJson('/api/users/me/integrations')->assertOk()->json())
            ->firstWhere('id', $authorized['integration_id']);

        $this->assertSame(IntegrationClientType::MCP_CLIENT, $row()['client_type']);
        $this->assertNull($row()['last_used_at']);

        // 連携トークンでの認証(Sanctum)が最終利用を更新する。
        $this->app['auth']->forgetGuards();
        $this->flushHeaders()->withToken($token)->getJson('/api/auth/me')->assertOk();
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        $this->assertNotNull($row()['last_used_at']);
        // Projection(application_integrations.last_used_at)へは書かない。
        $this->assertNull(ApplicationIntegration::query()->findOrFail($authorized['integration_id'])->last_used_at);
    }

    /**
     * 承認者候補の検索(approver:search)は、同意画面で参照系の項目として表示される(更新系にならない)。
     */
    public function test_approver_search_scope_is_shown_on_the_consent_page_as_a_read_scope(): void
    {
        $user = User::factory()->create();

        $data = $this->actingAs($user)->getJson('/api/users/me/integrations/mcp-link-requests?request='.urlencode($this->mcpLinkRequest([
            'scopes' => ['profile:self:read', IntegrationScopeType::APPROVER_SEARCH],
        ])))->assertOk()->json('data');

        $item = collect($data['scopes'])->firstWhere('key', IntegrationScopeType::APPROVER_SEARCH);
        $this->assertSame('承認者候補(氏名・所属)を検索する', $item['label']);
        $this->assertFalse($item['required']);
        $this->assertFalse($item['write']);
    }

    private function noneRequest(): string
    {
        $encode = fn (array $data) => rtrim(strtr(base64_encode((string) json_encode($data)), '+/', '-_'), '=');

        return $encode(['typ' => 'JWT', 'alg' => 'none']).'.'.$encode([
            'iss' => 'flow-office-mcp', 'client_id' => 'c', 'client_name' => 'Claude', 'verified' => true, 'redirect_host' => 'h',
            'scopes' => ['profile:self:read'], 'nonce' => $this->mcpNonce(), 'callback' => self::MCP_CALLBACK, 'exp' => time() + 600,
        ]).'.';
    }
}
