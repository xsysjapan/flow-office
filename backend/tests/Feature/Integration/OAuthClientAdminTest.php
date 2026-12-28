<?php

namespace Tests\Feature\Integration;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\EventSourcing\Rebuild\ReadModelRebuilder;
use App\Domain\Integration\Commands\DisableIntegration;
use App\Domain\Integration\Commands\RegisterIntegration;
use App\Domain\Integration\Commands\RevokeIntegration;
use App\Domain\Integration\Support\IntegrationRevocationReason;
use App\Domain\Integration\Commands\TrustOAuthClient;
use App\Domain\Integration\Support\OAuthClientContext;
use App\Models\ApplicationIntegration;
use App\Models\IntegrationClientType;
use App\Models\IntegrationScopeType;
use App\Models\OAuthClientState;
use App\Models\Role;
use App\Models\RoleAssignment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * 管理画面からのOAuth2クライアント(MCPクライアント)の登録・変更・削除・一覧(docs/changesets/20261224-admin-oauth-client-management)。
 * 外部(mcp)はHttp::fakeで差し替える。ユースケースの操作から、mcp・stored_events・信頼・連携の状態までを確かめる(domain-test)。
 */
class OAuthClientAdminTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = 'https://mcp.test/mcp';

    private const SECRET = 'mcp-admin-shared-secret-for-test-0123456789';

    private const CLIENT_ID = '0190c2a4-1111-7000-8000-000000000001';

    private const DYNAMIC_ID = '0190c2a4-2222-7000-8000-000000000002';

    private const ORPHAN_ID = '0190c2a4-3333-7000-8000-000000000003';

    private const CLIENT_SECRET = 'confidential-client-secret-once-only-9876';

    private const CLAUDE_URI = 'https://claude.ai/api/mcp/auth_callback';

    protected function setUp(): void
    {
        parent::setUp();

        config(['mcp_admin.base_url' => self::BASE, 'mcp_admin.shared_secret' => self::SECRET]);
        Http::preventStrayRequests();
        ReadModelRebuilder::clearHeartbeat();
    }

    protected function tearDown(): void
    {
        ReadModelRebuilder::clearHeartbeat();
        parent::tearDown();
    }

    private function admin(): User
    {
        $admin = User::factory()->create(['name' => '管理 花子']);
        $this->assignRole($admin, Role::query()->firstOrCreate(['code' => Role::ADMIN], ['name' => 'Admin']));

        return $admin;
    }

    /**
     * 指定の権限だけを持つ利用者(管理画面の入口 administration.settings を含む)。
     *
     * @param  array<int, string>  $codes
     */
    private function userWithPermissions(array $codes): User
    {
        $user = User::factory()->create(['name' => '権限 次郎']);

        $role = Role::query()->create(['code' => 'TEST_OAUTH_'.Str::upper(Str::random(12)), 'name' => 'OAuth test']);
        $role->update(['status' => 'active']);
        foreach ($codes as $code) {
            [$resource, $action] = explode('.', $code, 2);
            DB::table('permissions')->updateOrInsert(['code' => $code], ['resource' => $resource, 'action' => $action, 'created_at' => now(), 'updated_at' => now()]);
            $permissionId = DB::table('permissions')->where('code', $code)->value('id');
            DB::table('permission_role')->insertOrIgnore(['role_id' => $role->id, 'permission_id' => $permissionId]);
            DB::table('permission_scope_types')->insertOrIgnore(['permission_id' => $permissionId, 'scope_type' => 'global']);
        }

        $groupTypeId = DB::table('group_types')->where('code', 'TEST_ACCESS')->value('id')
            ?? DB::table('group_types')->insertGetId(['code' => 'TEST_ACCESS', 'name' => 'Test access', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $groupId = (string) Str::uuid();
        DB::table('groups')->insert(['id' => $groupId, 'group_type_id' => $groupTypeId, 'name' => 'Test access', 'code' => 'TEST_ACCESS_'.Str::upper(Str::random(12)), 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('memberships')->insert(['user_id' => $user->id, 'group_id' => $groupId, 'membership_kind' => 'member', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('features')->updateOrInsert(['code' => 'administration'], ['name' => 'administration', 'status' => 'active', 'updated_at' => now(), 'created_at' => now()]);
        $parentId = DB::table('features')->where('code', 'administration')->value('id');
        DB::table('features')->updateOrInsert(['code' => 'administration.settings'], ['name' => 'administration.settings', 'parent_feature_id' => $parentId, 'status' => 'active', 'updated_at' => now(), 'created_at' => now()]);
        DB::table('group_feature_assignments')->insertOrIgnore(['group_id' => $groupId, 'feature_id' => DB::table('features')->where('code', 'administration.settings')->value('id'), 'created_at' => now(), 'updated_at' => now()]);

        RoleAssignment::query()->create([
            'subject_type' => 'user',
            'subject_id' => $user->id,
            'role_id' => $role->id,
            'scope_type' => 'global',
            'scope_group_id' => null,
            'includes_descendants' => false,
            'status' => 'active',
            'assigned_by' => $user->id,
        ]);

        return $user;
    }

    /** @return array<string, mixed> mcpのクライアント1件 */
    private function mcpClient(array $overrides = []): array
    {
        return array_merge([
            'client_id' => self::CLIENT_ID,
            'name' => 'Claude',
            'redirect_uris' => [self::CLAUDE_URI],
            'is_confidential' => false,
            'token_endpoint_auth_method' => 'none',
            'registration_type' => 'pre_registered',
            'created_at' => '2026-12-24T10:00:00+00:00',
        ], $overrides);
    }

    /**
     * mcpの内部APIのふるまいを「METHOD パス」で指定する。値は応答か、例外を投げる関数。
     *
     * @param  array<string, mixed>  $routes
     */
    private function fakeMcp(array $routes): void
    {
        Http::fake(function (Request $request) use ($routes) {
            $key = $request->method().' '.parse_url($request->url(), PHP_URL_PATH);
            $route = $routes[$key] ?? null;

            if ($route instanceof \Closure) {
                return $route($request);
            }

            return $route ?? Http::response(['message' => 'not found', 'error_code' => 'client_not_found'], 404);
        });
    }

    private function eventCount(string $eventClass): int
    {
        return DB::table('stored_events')->where('event_class', $eventClass)->count();
    }

    /** @return array<string, mixed> */
    private function payloadOf(string $eventClass, ?string $clientId = null): array
    {
        $query = DB::table('stored_events')->where('event_class', $eventClass);
        if ($clientId !== null) {
            $query->where('aggregate_uuid', $clientId);
        }

        return json_decode((string) $query->orderBy('id')->value('event_properties'), true);
    }

    /** OAuth2クライアントを信頼済みとして記録する(状態の行を作る)。 */
    private function trustClient(User $admin, string $clientId = self::CLIENT_ID, string $name = 'Claude', string $redirectUri = self::CLAUDE_URI): void
    {
        app(CommandBus::class)->dispatch(new TrustOAuthClient(
            clientId: $clientId,
            changedByUserId: $admin->id,
            context: new OAuthClientContext($name, [$redirectUri], false),
        ));
    }

    private function mcpIntegration(User $owner, string $clientId, string $name = 'Claude'): ApplicationIntegration
    {
        $result = app(CommandBus::class)->dispatch(new RegisterIntegration(
            ownerUserId: $owner->id,
            clientType: IntegrationClientType::MCP_CLIENT,
            clientName: $name,
            purpose: null,
            scopes: [IntegrationScopeType::PROFILE_SELF_READ],
            registeredByUserId: $owner->id,
            clientId: $clientId,
            preRegistered: true,
        ));

        return $result['integration'];
    }

    private function disable(ApplicationIntegration $integration, User $actor): void
    {
        app(CommandBus::class)->dispatch(new DisableIntegration(
            integrationId: $integration->id,
            disabledByUserId: $actor->id,
        ));
    }

    private function registerBody(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Claude',
            'redirect_uris' => [self::CLAUDE_URI],
            'is_confidential' => false,
        ], $overrides);
    }

    // ---------------------------------------------------------------- 登録

    public function test_admin_registers_a_public_client_and_the_registration_is_recorded(): void
    {
        $admin = $this->admin();
        $this->fakeMcp(['POST /mcp/internal/clients' => Http::response($this->mcpClient(['client_secret' => null]), 201)]);

        $this->actingAs($admin)->postJson('/api/admin/oauth-clients', $this->registerBody(['is_trusted' => false]))
            ->assertCreated()
            ->assertJsonPath('client_id', self::CLIENT_ID)
            ->assertJsonPath('client_secret', null)
            ->assertJsonPath('is_confidential', false)
            ->assertJsonPath('client_state.trusted', false)
            ->assertJsonPath('client_state.trust_basis', 'none')
            ->assertJsonPath('integration_count', 0)
            ->assertJsonPath('is_orphan', false);

        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request->url() === self::BASE.'/internal/clients'
            && $request['name'] === 'Claude'
            && $request['is_confidential'] === false
            && $request->hasHeader('X-Mcp-Admin-Secret', self::SECRET));

        $this->assertSame(1, $this->eventCount('oauth_client.registered'));
        $payload = $this->payloadOf('oauth_client.registered');
        $this->assertSame(self::CLIENT_ID, $payload['clientId']);
        $this->assertSame('Claude', $payload['clientName']);
        $this->assertSame([self::CLAUDE_URI], $payload['redirectUris']);
        $this->assertFalse($payload['isConfidential']);
        $this->assertFalse($payload['trusted']);
        $this->assertSame('rotate', $payload['refreshTokenPolicy']);
        $this->assertSame($admin->id, $payload['registeredByUserId']);
    }

    public function test_confidential_client_shows_the_secret_once_and_it_is_never_stored_or_listed(): void
    {
        $admin = $this->admin();
        $this->fakeMcp([
            'POST /mcp/internal/clients' => Http::response($this->mcpClient(['is_confidential' => true, 'token_endpoint_auth_method' => 'client_secret_basic', 'client_secret' => self::CLIENT_SECRET]), 201),
            'GET /mcp/internal/clients' => Http::response(['data' => [$this->mcpClient(['is_confidential' => true, 'token_endpoint_auth_method' => 'client_secret_basic'])]]),
        ]);

        $this->actingAs($admin)->postJson('/api/admin/oauth-clients', $this->registerBody(['is_confidential' => true]))
            ->assertCreated()
            ->assertJsonPath('client_secret', self::CLIENT_SECRET)
            ->assertJsonPath('is_confidential', true)
            ->assertJsonPath('token_endpoint_auth_method', 'client_secret_basic');

        $payload = $this->payloadOf('oauth_client.registered');
        $this->assertTrue($payload['isConfidential']);
        $this->assertArrayNotHasKey('clientSecret', $payload);
        $this->assertArrayNotHasKey('client_secret', $payload);

        // stored_events の全行・ログ相当の記録に、シークレットが残っていない。
        $everything = json_encode(DB::table('stored_events')->get()->all());
        $this->assertStringNotContainsString(self::CLIENT_SECRET, (string) $everything);

        // 一覧にはシークレットを出さない(再表示不可)。
        $list = $this->actingAs($admin)->getJson('/api/admin/oauth-clients')->assertOk();
        $this->assertArrayNotHasKey('client_secret', $list->json('data.0'));
        $this->assertStringNotContainsString(self::CLIENT_SECRET, $list->getContent());
    }

    public function test_trusting_at_registration_records_the_state_as_admin_registered_and_the_policy(): void
    {
        $admin = $this->admin();
        $this->fakeMcp(['POST /mcp/internal/clients' => Http::response($this->mcpClient(['client_secret' => null]), 201)]);

        $this->actingAs($admin)->postJson('/api/admin/oauth-clients', $this->registerBody(['is_trusted' => true, 'refresh_token_policy' => 'reuse']))
            ->assertCreated()
            ->assertJsonPath('client_state.trusted', true)
            ->assertJsonPath('client_state.trust_basis', 'admin_registered')
            ->assertJsonPath('client_state.refresh_token_policy', 'reuse');

        $state = OAuthClientState::query()->whereKey(self::CLIENT_ID)->firstOrFail();
        $this->assertTrue($state->trusted);
        $this->assertSame('reuse', $state->refresh_token_policy);

        $payload = $this->payloadOf('oauth_client.registered');
        $this->assertTrue($payload['trusted']);
        $this->assertSame('reuse', $payload['refreshTokenPolicy']);
        $this->assertSame($admin->id, $payload['registeredByUserId']);
        // 新しいリダイレクトURLの自動信頼ルールが未信頼で作られる(同じ連鎖)。
        $this->assertSame(1, $this->eventCount('oauth_auto_trust_rule.registered'));
    }

    public function test_a_manager_with_only_the_manage_permission_can_register_a_trusted_client(): void
    {
        $manager = $this->userWithPermissions(['oauth_client.manage']);
        $this->fakeMcp(['POST /mcp/internal/clients' => Http::response($this->mcpClient(['client_secret' => null]), 201)]);

        $this->actingAs($manager)->postJson('/api/admin/oauth-clients', $this->registerBody(['is_trusted' => true]))
            ->assertCreated()
            ->assertJsonPath('client_state.trusted', true);

        $this->assertSame(1, $this->eventCount('oauth_client.registered'));
    }

    public function test_registration_defaults_to_trusted_when_the_flag_is_omitted_and_rotate(): void
    {
        $admin = $this->admin();
        $this->fakeMcp(['POST /mcp/internal/clients' => Http::response($this->mcpClient(['client_secret' => null]), 201)]);

        $this->actingAs($admin)->postJson('/api/admin/oauth-clients', $this->registerBody())->assertCreated()
            ->assertJsonPath('client_state.trusted', true);

        $this->assertTrue($this->payloadOf('oauth_client.registered')['trusted']);
        $this->assertSame('rotate', $this->payloadOf('oauth_client.registered')['refreshTokenPolicy']);
    }

    /**
     * redirect URIと名前の検証(FormRequest相当。mcpは呼ばない)。
     */
    public function test_invalid_names_and_redirect_uris_are_rejected_without_calling_mcp(): void
    {
        $admin = $this->admin();
        Http::fake();

        $tooMany = array_map(fn (int $i) => "https://a{$i}.example.com/cb", range(1, 11));
        $cases = [
            'http non-local' => [['redirect_uris' => ['http://example.com/cb']], 'redirect_uris.0'],
            'wildcard' => [['redirect_uris' => ['https://*.example.com/cb']], 'redirect_uris.0'],
            'fragment' => [['redirect_uris' => ['https://example.com/cb#x']], 'redirect_uris.0'],
            'userinfo' => [['redirect_uris' => ['https://u@example.com/cb']], 'redirect_uris.0'],
            'custom scheme' => [['redirect_uris' => ['myapp://callback']], 'redirect_uris.0'],
            'dot dot' => [['redirect_uris' => ['https://example.com/a/../cb']], 'redirect_uris.0'],
            'backslash' => [['redirect_uris' => ['https://example.com\\cb']], 'redirect_uris.0'],
            'too long' => [['redirect_uris' => ['https://example.com/'.str_repeat('a', 2048)]], 'redirect_uris.0'],
            'duplicate after normalization' => [['redirect_uris' => ['https://a.example/cb', 'https://A.example/cb']], 'redirect_uris'],
            'eleven uris' => [['redirect_uris' => $tooMany], 'redirect_uris'],
            'no uris' => [['redirect_uris' => []], 'redirect_uris'],
            'empty name' => [['name' => ''], 'name'],
            'name too long' => [['name' => str_repeat('名', 256)], 'name'],
        ];

        foreach ($cases as [$overrides, $field]) {
            $this->actingAs($admin)->postJson('/api/admin/oauth-clients', $this->registerBody($overrides))
                ->assertStatus(422)
                ->assertJsonValidationErrors([$field]);
        }

        Http::assertNothingSent();
        $this->assertSame(0, $this->eventCount('oauth_client.registered'));
    }

    /**
     * redirect URIの件数エラーは日本語で返す(英語の既定メッセージにしない)。
     */
    public function test_redirect_uri_count_errors_are_in_japanese(): void
    {
        $admin = $this->admin();
        Http::fake();

        $tooMany = array_map(fn (int $i) => "https://a{$i}.example.com/cb", range(1, 11));
        $cases = [
            'eleven uris' => [['redirect_uris' => $tooMany], 'リダイレクトURIは10件までです。'],
            'empty array' => [['redirect_uris' => []], 'リダイレクトURIを1件以上指定してください。'],
        ];

        foreach ($cases as [$overrides, $message]) {
            $this->actingAs($admin)->postJson('/api/admin/oauth-clients', $this->registerBody($overrides))
                ->assertStatus(422)
                ->assertJsonPath('errors.redirect_uris.0', $message);
        }

        $this->actingAs($admin)->patchJson('/api/admin/oauth-clients/'.self::CLIENT_ID, ['name' => 'X', 'redirect_uris' => $tooMany])
            ->assertStatus(422)
            ->assertJsonPath('errors.redirect_uris.0', 'リダイレクトURIは10件までです。');

        Http::assertNothingSent();
    }

    public function test_local_http_redirect_uris_are_accepted(): void
    {
        $admin = $this->admin();
        $this->fakeMcp(['POST /mcp/internal/clients' => Http::response($this->mcpClient(['redirect_uris' => ['http://localhost:3000/cb']]), 201)]);

        $this->actingAs($admin)->postJson('/api/admin/oauth-clients', $this->registerBody(['redirect_uris' => ['http://localhost:3000/cb']]))
            ->assertCreated();

        $this->assertSame(1, $this->eventCount('oauth_client.registered'));
    }

    /**
     * 登録の記録が失敗したら、mcpの登録を取り消す(補償。best effort)。元のエラーは返す。
     */
    public function test_when_recording_the_registration_fails_the_mcp_client_is_removed_again(): void
    {
        $admin = $this->admin();
        DB::unprepared("CREATE TRIGGER fail_mcp_client_registered BEFORE INSERT ON stored_events WHEN NEW.event_class = 'oauth_client.registered' BEGIN SELECT RAISE(ABORT, 'forced failure'); END;");
        $this->fakeMcp([
            'POST /mcp/internal/clients' => Http::response($this->mcpClient(['client_secret' => null]), 201),
            'DELETE /mcp/internal/clients/'.self::CLIENT_ID => Http::response(null, 204),
        ]);

        try {
            $this->actingAs($admin)->postJson('/api/admin/oauth-clients', $this->registerBody())->assertStatus(500);
        } finally {
            DB::unprepared('DROP TRIGGER fail_mcp_client_registered');
        }

        Http::assertSent(fn (Request $request) => $request->method() === 'DELETE'
            && $request->url() === self::BASE.'/internal/clients/'.self::CLIENT_ID);
        $this->assertSame(0, $this->eventCount('oauth_client.registered'));
    }

    // ---------------------------------------------------------------- 変更

    public function test_update_changes_name_and_redirect_uris_and_the_trust_stays(): void
    {
        $admin = $this->admin();
        $this->trustClient($admin);
        $newUri = 'https://claude.ai/api/mcp/auth_callback2';
        $this->fakeMcp(['PATCH /mcp/internal/clients/'.self::CLIENT_ID => Http::response($this->mcpClient(['name' => 'Claude Desktop', 'redirect_uris' => [$newUri]]))]);

        $this->actingAs($admin)->patchJson('/api/admin/oauth-clients/'.self::CLIENT_ID, ['name' => 'Claude Desktop', 'redirect_uris' => [$newUri]])
            ->assertOk()
            ->assertJsonPath('name', 'Claude Desktop')
            ->assertJsonPath('redirect_uris.0', $newUri)
            ->assertJsonPath('client_state.trusted', true);

        Http::assertSent(fn (Request $request) => $request->method() === 'PATCH'
            && $request->url() === self::BASE.'/internal/clients/'.self::CLIENT_ID
            && $request['name'] === 'Claude Desktop'
            && $request['redirect_uris'] === [$newUri]);

        $this->assertSame(1, $this->eventCount('oauth_client.updated'));
        $payload = $this->payloadOf('oauth_client.updated');
        $this->assertSame('Claude Desktop', $payload['clientName']);
        $this->assertSame($admin->id, $payload['updatedByUserId']);

        // 信頼はリダイレクトURLの変更で変わらない。状態の名前・URLは変更に追随する。
        $state = OAuthClientState::query()->whereKey(self::CLIENT_ID)->firstOrFail();
        $this->assertTrue($state->trusted);
        $this->assertSame('Claude Desktop', $state->client_name);
        $this->assertSame([$newUri], $state->redirect_uris);
    }

    public function test_updating_a_dynamically_registered_client_is_rejected_and_records_nothing(): void
    {
        $admin = $this->admin();
        $this->fakeMcp(['PATCH /mcp/internal/clients/'.self::DYNAMIC_ID => Http::response(['message' => 'x', 'error_code' => 'client_not_editable'], 422)]);

        $this->actingAs($admin)->patchJson('/api/admin/oauth-clients/'.self::DYNAMIC_ID, ['name' => 'X', 'redirect_uris' => [self::CLAUDE_URI]])
            ->assertStatus(422)
            ->assertJsonPath('message', 'このアプリは編集できません(MCPの自動登録によるアプリです)。');

        $this->assertSame(0, $this->eventCount('oauth_client.updated'));
    }

    public function test_updating_an_unknown_client_is_404_and_records_nothing(): void
    {
        $admin = $this->admin();
        $this->fakeMcp(['PATCH /mcp/internal/clients/'.self::ORPHAN_ID => Http::response(['message' => 'x', 'error_code' => 'client_not_found'], 404)]);

        $this->actingAs($admin)->patchJson('/api/admin/oauth-clients/'.self::ORPHAN_ID, ['name' => 'X', 'redirect_uris' => [self::CLAUDE_URI]])
            ->assertNotFound();

        $this->assertSame(0, $this->eventCount('oauth_client.updated'));
    }

    // ---------------------------------------------------------------- 削除

    public function test_delete_removes_the_client_revokes_its_integrations_and_removes_its_state(): void
    {
        $admin = $this->admin();
        $owner = User::factory()->create();
        $this->trustClient($admin);
        $active = $this->mcpIntegration($owner, self::CLIENT_ID);
        $otherOwner = User::factory()->create();
        $disabled = $this->mcpIntegration($otherOwner, self::CLIENT_ID);
        $this->disable($disabled, $otherOwner);
        $other = $this->mcpIntegration($owner, self::DYNAMIC_ID, 'Other');
        $tokenIds = [$active->personal_access_token_id, $disabled->personal_access_token_id];
        $this->fakeMcp(['DELETE /mcp/internal/clients/'.self::CLIENT_ID => Http::response(null, 204)]);

        $this->actingAs($admin)->deleteJson('/api/admin/oauth-clients/'.self::CLIENT_ID)->assertNoContent();

        Http::assertSent(fn (Request $request) => $request->method() === 'DELETE'
            && $request->url() === self::BASE.'/internal/clients/'.self::CLIENT_ID
            && $request->hasHeader('X-Mcp-Admin-Secret', self::SECRET));

        // 連携は理由 client_deleted で削除される(トークンも削除)。
        foreach ([$active, $disabled] as $integration) {
            $row = ApplicationIntegration::query()->findOrFail($integration->id);
            $this->assertSame('revoked', $row->status);
            $this->assertSame('client_deleted', $row->revoked_reason);
        }
        foreach ($tokenIds as $tokenId) {
            $this->assertFalse(PersonalAccessToken::query()->whereKey($tokenId)->exists());
        }
        // 同じ利用者の別のクライアントの連携は残る。
        $this->assertSame('active', ApplicationIntegration::query()->findOrFail($other->id)->status);

        // OAuth2クライアントの状態の行は消える。
        $this->assertFalse(OAuthClientState::query()->whereKey(self::CLIENT_ID)->exists());

        $this->assertSame(1, $this->eventCount('oauth_client.deleted'));
        $deleted = $this->payloadOf('oauth_client.deleted');
        $this->assertSame('Claude', $deleted['clientName']);
        $this->assertSame($admin->id, $deleted['deletedByUserId']);
        $this->assertSame(2, $this->eventCount('application_integration.revoked'));
        $this->assertSame('client_deleted', $this->payloadOf('application_integration.revoked', $active->id)['reason']);
        $this->assertSame($admin->id, $this->payloadOf('application_integration.revoked', $active->id)['revokedByUserId']);
    }

    public function test_deleting_again_is_idempotent_and_records_no_second_event(): void
    {
        $admin = $this->admin();
        $this->trustClient($admin);
        $this->fakeMcp(['DELETE /mcp/internal/clients/'.self::CLIENT_ID => Http::response(null, 204)]);

        $this->actingAs($admin)->deleteJson('/api/admin/oauth-clients/'.self::CLIENT_ID)->assertNoContent();
        $this->actingAs($admin)->deleteJson('/api/admin/oauth-clients/'.self::CLIENT_ID)->assertNoContent();

        Http::assertSentCount(2);
        $this->assertSame(1, $this->eventCount('oauth_client.deleted'));
        $this->assertSame(0, $this->eventCount('oauth_client.untrusted'));
    }

    public function test_a_manager_without_the_trust_permission_can_delete_and_the_state_is_removed(): void
    {
        $admin = $this->admin();
        $this->trustClient($admin);
        $manager = $this->userWithPermissions(['oauth_client.manage']);
        $this->fakeMcp(['DELETE /mcp/internal/clients/'.self::CLIENT_ID => Http::response(null, 204)]);

        $this->actingAs($manager)->deleteJson('/api/admin/oauth-clients/'.self::CLIENT_ID)->assertNoContent();

        $this->assertFalse(OAuthClientState::query()->whereKey(self::CLIENT_ID)->exists());
        $this->assertSame(1, $this->eventCount('oauth_client.deleted'));
        $this->assertSame($manager->id, $this->payloadOf('oauth_client.deleted')['deletedByUserId']);
    }

    public function test_an_orphan_that_mcp_no_longer_has_is_cleaned_up_by_delete(): void
    {
        $admin = $this->admin();
        $owner = User::factory()->create();
        $this->trustClient($admin, self::ORPHAN_ID, 'Old app', 'https://old.example/cb');
        $integration = $this->mcpIntegration($owner, self::ORPHAN_ID, 'Old app');
        // mcpは既に無い(DELETEは存在しなくても204)。
        $this->fakeMcp(['DELETE /mcp/internal/clients/'.self::ORPHAN_ID => Http::response(null, 204)]);

        $this->actingAs($admin)->deleteJson('/api/admin/oauth-clients/'.self::ORPHAN_ID)->assertNoContent();

        $this->assertSame('client_deleted', ApplicationIntegration::query()->findOrFail($integration->id)->revoked_reason);
        $this->assertFalse(OAuthClientState::query()->whereKey(self::ORPHAN_ID)->exists());
        $this->assertSame(1, $this->eventCount('oauth_client.deleted'));
        $this->assertSame('Old app', $this->payloadOf('oauth_client.deleted')['clientName']);
    }

    public function test_delete_when_mcp_is_unreachable_records_nothing_and_keeps_the_integrations(): void
    {
        $admin = $this->admin();
        $owner = User::factory()->create();
        $this->trustClient($admin);
        $integration = $this->mcpIntegration($owner, self::CLIENT_ID);
        $this->fakeMcp(['DELETE /mcp/internal/clients/'.self::CLIENT_ID => fn () => throw new ConnectionException('cURL error 7: Failed to connect')]);

        $this->actingAs($admin)->deleteJson('/api/admin/oauth-clients/'.self::CLIENT_ID)
            ->assertStatus(422)
            ->assertJsonPath('message', 'OAuthアプリの管理サーバー(MCP)に接続できませんでした。');

        $this->assertSame('active', ApplicationIntegration::query()->findOrFail($integration->id)->status);
        $this->assertTrue(OAuthClientState::query()->whereKey(self::CLIENT_ID)->exists());
        $this->assertSame(0, $this->eventCount('oauth_client.deleted'));
    }

    // ---------------------------------------------------------------- 一覧

    public function test_list_shows_sorted_clients_with_client_state_counts_and_orphans_without_n_plus_one(): void
    {
        $admin = $this->admin();
        $owner = User::factory()->create();
        $this->trustClient($admin);
        $this->mcpIntegration($owner, self::CLIENT_ID);
        $this->mcpIntegration($owner, self::CLIENT_ID);
        $disabled = $this->mcpIntegration($owner, self::CLIENT_ID);
        $this->disable($disabled, $owner);
        $revoked = $this->mcpIntegration($owner, self::CLIENT_ID);
        app(CommandBus::class)->dispatch(new RevokeIntegration(
            integrationId: $revoked->id,
            revokedByUserId: $owner->id,
            reason: IntegrationRevocationReason::USER,
        ));
        $this->mcpIntegration($owner, self::ORPHAN_ID, 'Old app');

        $this->fakeMcp(['GET /mcp/internal/clients' => Http::response(['data' => [
            $this->mcpClient(['client_id' => self::CLIENT_ID, 'name' => 'Zeta', 'is_confidential' => true, 'token_endpoint_auth_method' => 'client_secret_basic']),
            $this->mcpClient(['client_id' => self::DYNAMIC_ID, 'name' => 'Alpha', 'registration_type' => 'dynamic', 'redirect_uris' => ['https://dyn.example/cb']]),
        ]])]);

        $queries = 0;
        DB::listen(function ($query) use (&$queries) {
            if (str_contains($query->sql, 'application_integrations')) {
                $queries++;
            }
        });

        $data = $this->actingAs($admin)->getJson('/api/admin/oauth-clients')->assertOk()->json('data');

        $this->assertLessThanOrEqual(2, $queries, 'application_integrations を件数ごとに読んでいないこと');
        $this->assertSame(['Alpha', 'Old app', 'Zeta'], array_column($data, 'name'));

        $alpha = $data[0];
        $this->assertSame(['client_id' => self::DYNAMIC_ID, 'registration_type' => 'dynamic', 'integration_count' => 0, 'is_orphan' => false],
            array_intersect_key($alpha, array_flip(['client_id', 'registration_type', 'integration_count', 'is_orphan'])));
        $this->assertArrayNotHasKey('is_certified', $alpha);
        $this->assertFalse($alpha['client_state']['recorded']);
        $this->assertFalse($alpha['client_state']['trusted']);

        $orphan = $data[1];
        $this->assertTrue($orphan['is_orphan']);
        $this->assertSame(self::ORPHAN_ID, $orphan['client_id']);
        $this->assertSame('unknown', $orphan['registration_type']);
        $this->assertSame([], $orphan['redirect_uris']);
        $this->assertSame(1, $orphan['integration_count']);
        // mcpに無い孤児は認証方式が分からないのでnull(推測で埋めない)。
        $this->assertNull($orphan['token_endpoint_auth_method']);

        $this->assertSame('none', $alpha['token_endpoint_auth_method']);

        $zeta = $data[2];
        // mcpの認証方式をそのまま通す(一覧で機密(Basic)かどうかが分かる)。
        $this->assertSame('client_secret_basic', $zeta['token_endpoint_auth_method']);
        $this->assertTrue($zeta['client_state']['trusted']);
        $this->assertSame('manual', $zeta['client_state']['trust_basis']);
        // 有効2・無効化中1。削除済みは数えない。
        $this->assertSame(3, $zeta['integration_count']);
        $this->assertFalse($zeta['is_orphan']);
    }

    public function test_list_tells_how_each_client_was_registered(): void
    {
        $admin = $this->admin();
        $adminRegistered = '0190c2a4-4444-7000-8000-000000000004';
        $this->fakeMcp([
            'POST /mcp/internal/clients' => Http::response($this->mcpClient(['client_id' => $adminRegistered, 'name' => 'Admin made', 'client_secret' => null]), 201),
            'GET /mcp/internal/clients' => Http::response(['data' => [
                $this->mcpClient(['client_id' => $adminRegistered, 'name' => 'Admin made']),
                $this->mcpClient(['client_id' => self::CLIENT_ID, 'name' => 'Cli made']),
                $this->mcpClient(['client_id' => self::DYNAMIC_ID, 'name' => 'Dcr made', 'registration_type' => 'dynamic']),
            ]]),
        ]);
        $this->actingAs($admin)->postJson('/api/admin/oauth-clients', $this->registerBody(['name' => 'Admin made']))->assertCreated();
        // CLI登録のクライアントが初回の許可で記録されても(oauth_client.recordedだけ)、管理画面の登録とは見なさない。
        $this->mcpIntegration($this->admin(), self::CLIENT_ID);

        $rows = collect($this->actingAs($admin)->getJson('/api/admin/oauth-clients')->assertOk()->json('data'))->keyBy('client_id');

        $this->assertSame('admin', $rows[$adminRegistered]['registered_via']);
        $this->assertSame('pre_registered', $rows[self::CLIENT_ID]['registered_via']);
        $this->assertSame('dcr', $rows[self::DYNAMIC_ID]['registered_via']);
    }

    // ---------------------------------------------------------------- 権限

    public function test_users_without_the_permission_get_403_on_every_endpoint(): void
    {
        $employee = User::factory()->create();
        $this->assignRole($employee, Role::query()->firstOrCreate(['code' => Role::EMPLOYEE], ['name' => 'Employee']));
        $adminFeatureOnly = User::factory()->create();
        $this->assignRole($adminFeatureOnly, Role::query()->firstOrCreate(['code' => Role::HR_STAFF], ['name' => 'HR']));
        $trustOnly = $this->userWithPermissions(['oauth_client.trust']);
        Http::fake();

        foreach ([$employee, $adminFeatureOnly, $trustOnly] as $user) {
            $this->actingAs($user)->getJson('/api/admin/oauth-clients')->assertForbidden();
            $this->actingAs($user)->postJson('/api/admin/oauth-clients', $this->registerBody())->assertForbidden();
            $this->actingAs($user)->patchJson('/api/admin/oauth-clients/'.self::CLIENT_ID, ['name' => 'X', 'redirect_uris' => [self::CLAUDE_URI]])->assertForbidden();
            $this->actingAs($user)->deleteJson('/api/admin/oauth-clients/'.self::CLIENT_ID)->assertForbidden();
        }

        Http::assertNothingSent();
        $this->assertSame(0, $this->eventCount('oauth_client.registered'));
        $this->assertSame(0, $this->eventCount('oauth_client.deleted'));
    }

    public function test_a_limited_ability_token_cannot_manage_oauth_clients(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin, ['attendance:read']);
        Http::fake();

        $this->getJson('/api/admin/oauth-clients')->assertForbidden();
        $this->deleteJson('/api/admin/oauth-clients/'.self::CLIENT_ID)->assertForbidden();

        Http::assertNothingSent();
    }

    // ---------------------------------------------------------------- mcpの障害

    public function test_when_mcp_is_not_configured_the_admin_gets_422_and_nothing_is_recorded(): void
    {
        $admin = $this->admin();
        config(['mcp_admin.base_url' => null]);
        Http::fake();

        $this->actingAs($admin)->getJson('/api/admin/oauth-clients')
            ->assertStatus(422)
            ->assertJsonPath('message', 'MCPが設定されていません');
        $this->actingAs($admin)->postJson('/api/admin/oauth-clients', $this->registerBody())
            ->assertStatus(422)
            ->assertJsonPath('message', 'MCPが設定されていません');
        $this->actingAs($admin)->deleteJson('/api/admin/oauth-clients/'.self::CLIENT_ID)->assertStatus(422);

        Http::assertNothingSent();
        $this->assertSame(0, $this->eventCount('oauth_client.registered'));
        $this->assertSame(0, $this->eventCount('oauth_client.deleted'));
    }

    /**
     * mcpが応答しない・拒否する(到達不能・タイムアウト・503・401・404 admin_api_disabled)ときは422。何も記録しない。
     *
     * @return iterable<string, array{0: mixed}>
     */
    public static function mcpFailures(): iterable
    {
        yield 'unreachable' => [fn () => throw new ConnectionException('cURL error 7: Failed to connect')];
        yield 'timeout' => [fn () => throw new ConnectionException('cURL error 28: Operation timed out')];
        yield '503 mcp disabled' => [fn () => Http::response(['message' => 'disabled', 'error_code' => 'admin_api_disabled'], 503)];
        yield '401 wrong secret' => [fn () => Http::response(['message' => 'unauthorized', 'error_code' => 'unauthorized'], 401)];
        yield '404 admin api disabled' => [fn () => Http::response(['message' => 'disabled', 'error_code' => 'admin_api_disabled'], 404)];
    }

    #[DataProvider('mcpFailures')]
    public function test_mcp_failures_on_registration_return_422_and_record_nothing(mixed $response): void
    {
        $admin = $this->admin();
        $this->fakeMcp(['POST /mcp/internal/clients' => $response]);

        $result = $this->actingAs($admin)->postJson('/api/admin/oauth-clients', $this->registerBody())
            ->assertStatus(422)
            ->assertJsonPath('message', 'OAuthアプリの管理サーバー(MCP)に接続できませんでした。');

        $this->assertStringNotContainsString(self::SECRET, $result->getContent());
        $this->assertSame(0, $this->eventCount('oauth_client.registered'));
    }

    #[DataProvider('mcpFailures')]
    public function test_mcp_failures_on_listing_return_422(mixed $response): void
    {
        $admin = $this->admin();
        $this->fakeMcp(['GET /mcp/internal/clients' => $response]);

        $result = $this->actingAs($admin)->getJson('/api/admin/oauth-clients')
            ->assertStatus(422)
            ->assertJsonPath('message', 'OAuthアプリの管理サーバー(MCP)に接続できませんでした。');

        $this->assertStringNotContainsString(self::SECRET, $result->getContent());
    }

    public function test_a_timeout_on_update_records_nothing(): void
    {
        $admin = $this->admin();
        $this->trustClient($admin);
        $this->fakeMcp(['PATCH /mcp/internal/clients/'.self::CLIENT_ID => fn () => throw new ConnectionException('cURL error 28: Operation timed out')]);

        $this->actingAs($admin)->patchJson('/api/admin/oauth-clients/'.self::CLIENT_ID, ['name' => 'X', 'redirect_uris' => [self::CLAUDE_URI]])
            ->assertStatus(422);

        $this->assertSame(0, $this->eventCount('oauth_client.updated'));
    }
}
