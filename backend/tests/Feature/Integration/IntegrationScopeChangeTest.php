<?php

namespace Tests\Feature\Integration;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\Integration\Commands\RegisterIntegration;
use App\Models\ApplicationIntegration;
use App\Models\IntegrationClientType;
use App\Models\IntegrationScopeType;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsMcpLinkRequests;
use Tests\TestCase;

/**
 * 連携の許可する操作(スコープ)の変更(PATCH /users/me/integrations/{id}/scopes)。
 * changesets/20261220-integration-scope-edit の受け入れ条件・決定2〜5・9〜13。
 */
class IntegrationScopeChangeTest extends TestCase
{
    use BuildsMcpLinkRequests;
    use RefreshDatabase;

    private const PROFILE = IntegrationScopeType::PROFILE_SELF_READ;

    private const READ = IntegrationScopeType::ATTENDANCE_SELF_READ;

    private const CLOCK = IntegrationScopeType::ATTENDANCE_SELF_CLOCK;

    private const LEAVE_READ = IntegrationScopeType::LEAVE_SELF_READ;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureMcpLink();
    }

    private function url(string $integrationId): string
    {
        return "/api/users/me/integrations/{$integrationId}/scopes";
    }

    /** 連携の登録(Commandを直接発行。登録の経路は別のテストで確かめる)。 */
    private function register(User $owner, string $clientType, array $scopes, array $mcp = []): array
    {
        // 登録時に発行者本人の権限を検査する(RegisterIntegrationHandler)ため、初期スコープに必要なPermissionを付与する。
        foreach ([self::READ => 'attendance.read', self::CLOCK => 'attendance.update'] as $scope => $permission) {
            if (in_array($scope, $scopes, true)) {
                $this->grantSelfPermission($owner, $permission);
            }
        }

        $result = app(CommandBus::class)->dispatch(new RegisterIntegration(
            ownerUserId: $owner->id,
            clientType: $clientType,
            clientName: $mcp === [] ? 'API' : 'Claude',
            purpose: null,
            scopes: $scopes,
            registeredByUserId: $owner->id,
            operationRoute: $mcp === [] ? null : 'mcp',
            clientId: $mcp['client_id'] ?? null,
            preRegistered: $mcp['verified'] ?? null,
            claimScopes: $mcp['claim_scopes'] ?? null,
        ));

        return ['integration' => $result['integration'], 'token' => $result['plainTextToken']];
    }

    private function personal(User $owner, array $scopes): array
    {
        return $this->register($owner, IntegrationClientType::API_CLIENT, $scopes);
    }

    private function mcp(User $owner, array $scopes, bool $verified, array $claimScopes, string $clientId = 'client-1'): array
    {
        return $this->register($owner, IntegrationClientType::MCP_CLIENT, $scopes, [
            'client_id' => $clientId, 'verified' => $verified, 'claim_scopes' => $claimScopes,
        ]);
    }

    /** セッション(通常ログイン)として操作する。前の認証の状態は持ち越さない。 */
    private function asSession(User $user): static
    {
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        return $this->actingAs($user);
    }

    /** 連携のトークンとして操作する(MCPの呼び出しと同じ)。 */
    private function asToken(string $plainToken): static
    {
        $this->app['auth']->forgetGuards();

        return $this->flushHeaders()->withToken($plainToken);
    }

    private function scopesChangedCount(): int
    {
        return DB::table('stored_events')->where('event_class', 'application_integration.scopes_changed')->count();
    }

    private function storedScopes(string $integrationId): array
    {
        $scopes = DB::table('integration_scopes')->where('integration_id', $integrationId)->pluck('scope')->all();
        sort($scopes);

        return $scopes;
    }

    private function abilities(ApplicationIntegration $integration): array
    {
        $abilities = PersonalAccessToken::query()->findOrFail($integration->fresh()->personal_access_token_id)->abilities;
        sort($abilities);

        return $abilities;
    }

    private function sorted(array $scopes): array
    {
        sort($scopes);

        return $scopes;
    }

    public function test_the_owner_shrinks_a_personal_integration_and_the_token_follows_from_the_next_request(): void
    {
        $owner = User::factory()->create();
        ['integration' => $integration, 'token' => $token] = $this->personal($owner, [self::PROFILE, self::READ, self::CLOCK]);

        $this->asSession($owner)->patchJson($this->url($integration->id), ['scopes' => [self::PROFILE, self::READ]])
            ->assertOk()
            ->assertJsonPath('data.id', $integration->id);

        // 次のリクエストから反映される(トークン文字列は変わらない=再発行ではない)。
        $this->assertSame($this->sorted([self::PROFILE, self::READ]), $this->abilities($integration));
        $this->assertSame($this->sorted([self::PROFILE, self::READ]), $this->storedScopes($integration->id));
        $this->asToken($token)->postJson('/api/attendance/clock-in')->assertForbidden();
        $this->asToken($token)->getJson('/api/access/me')->assertOk()->assertJsonPath('token_scopes', [self::PROFILE, self::READ]);
    }

    public function test_the_owner_expands_a_personal_integration_and_profile_is_always_kept(): void
    {
        $owner = User::factory()->create();
        ['integration' => $integration] = $this->personal($owner, [self::PROFILE]);

        // profileを送らなくても含まれる(422にしない)。
        $this->asSession($owner)->patchJson($this->url($integration->id), ['scopes' => [self::READ]])->assertOk();

        $this->assertSame($this->sorted([self::PROFILE, self::READ]), $this->storedScopes($integration->id));
        $this->assertSame($this->sorted([self::PROFILE, self::READ]), $this->abilities($integration));
    }

    public function test_an_empty_list_keeps_only_profile_and_is_not_a_validation_error(): void
    {
        $owner = User::factory()->create();
        ['integration' => $integration] = $this->personal($owner, [self::PROFILE, self::READ]);

        $this->asSession($owner)->patchJson($this->url($integration->id), ['scopes' => []])->assertOk();

        $this->assertSame([self::PROFILE], $this->storedScopes($integration->id));
    }

    public function test_an_unchanged_request_returns_200_and_records_no_event(): void
    {
        $owner = User::factory()->create();
        ['integration' => $integration] = $this->personal($owner, [self::PROFILE, self::READ]);

        $this->asSession($owner)->patchJson($this->url($integration->id), ['scopes' => [self::READ, self::PROFILE, self::READ]])->assertOk();
        $this->assertSame(0, $this->scopesChangedCount());

        $this->asSession($owner)->patchJson($this->url($integration->id), ['scopes' => [self::PROFILE, self::READ]])->assertOk();
        $this->assertSame(0, $this->scopesChangedCount());
    }

    public function test_an_unknown_scope_is_rejected_with_422_on_scopes_and_nothing_is_recorded(): void
    {
        $owner = User::factory()->create();
        ['integration' => $integration] = $this->personal($owner, [self::PROFILE]);

        $this->asSession($owner)->patchJson($this->url($integration->id), ['scopes' => [self::PROFILE, 'admin:everything']])
            ->assertStatus(422)->assertJsonValidationErrors('scopes');

        $this->assertSame(0, $this->scopesChangedCount());
        $this->assertSame([self::PROFILE], $this->storedScopes($integration->id));
    }

    public function test_a_stopped_integration_cannot_be_changed(): void
    {
        $owner = User::factory()->create();
        ['integration' => $integration] = $this->personal($owner, [self::PROFILE, self::READ]);
        $this->asSession($owner)->postJson("/api/users/me/integrations/{$integration->id}/revoke")->assertOk();

        $this->asSession($owner)->patchJson($this->url($integration->id), ['scopes' => [self::PROFILE]])
            ->assertStatus(422)->assertJsonValidationErrors('scopes');

        $this->assertSame(0, $this->scopesChangedCount());
    }

    public function test_an_integration_without_a_token_is_refused_before_anything_is_recorded(): void
    {
        $owner = User::factory()->create();
        ['integration' => $integration] = $this->personal($owner, [self::PROFILE]);
        DB::table('application_integrations')->where('id', $integration->id)->update(['personal_access_token_id' => null]);

        $this->asSession($owner)->patchJson($this->url($integration->id), ['scopes' => [self::PROFILE, self::READ]])
            ->assertStatus(422)->assertJsonValidationErrors('scopes');

        $this->assertSame(0, $this->scopesChangedCount());
        $this->assertSame([self::PROFILE], $this->storedScopes($integration->id));
    }

    public function test_another_employee_gets_403_and_an_unknown_integration_gets_404(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        ['integration' => $integration] = $this->personal($owner, [self::PROFILE]);

        $this->asSession($other)->patchJson($this->url($integration->id), ['scopes' => [self::PROFILE, self::READ]])->assertForbidden();
        $this->asSession($owner)->patchJson($this->url((string) Str::uuid()), ['scopes' => [self::PROFILE]])->assertNotFound();

        $this->assertSame(0, $this->scopesChangedCount());
    }

    public function test_an_administrator_may_shrink_but_not_expand_and_a_mixed_change_is_refused_as_a_whole(): void
    {
        $owner = User::factory()->create();
        $admin = User::factory()->create();
        $this->assignRole($admin, Role::query()->firstOrCreate(['code' => Role::ADMIN], ['name' => 'Admin']));
        ['integration' => $integration] = $this->personal($owner, [self::PROFILE, self::READ, self::CLOCK]);

        // 縮小は可。
        $this->asSession($admin)->patchJson($this->url($integration->id), ['scopes' => [self::PROFILE, self::READ]])->assertOk();
        $this->assertSame($this->sorted([self::PROFILE, self::READ]), $this->storedScopes($integration->id));

        // 拡大は403。
        $this->asSession($admin)->patchJson($this->url($integration->id), ['scopes' => [self::PROFILE, self::READ, self::CLOCK]])->assertForbidden();

        // 混在(縮小+拡大)も全体が403。何も変わらない。
        $this->asSession($admin)->patchJson($this->url($integration->id), ['scopes' => [self::PROFILE, self::LEAVE_READ]])->assertForbidden();
        $this->assertSame($this->sorted([self::PROFILE, self::READ]), $this->storedScopes($integration->id));
        $this->assertSame($this->sorted([self::PROFILE, self::READ]), $this->abilities($integration));
        $this->assertSame(1, $this->scopesChangedCount());
    }

    public function test_an_administrator_who_owns_the_integration_may_expand_it(): void
    {
        $admin = User::factory()->create();
        $this->assignRole($admin, Role::query()->firstOrCreate(['code' => Role::ADMIN], ['name' => 'Admin']));
        ['integration' => $integration] = $this->personal($admin, [self::PROFILE]);

        $this->asSession($admin)->patchJson($this->url($integration->id), ['scopes' => [self::PROFILE, self::READ]])->assertOk();

        $this->assertSame($this->sorted([self::PROFILE, self::READ]), $this->storedScopes($integration->id));
    }

    public function test_an_mcp_client_expansion_follows_the_trust_of_the_oauth_client_and_untrusting_takes_effect(): void
    {
        $owner = User::factory()->create();
        ['integration' => $integration] = $this->mcp($owner, [self::PROFILE, self::READ], verified: false, claimScopes: [self::PROFILE, self::READ, self::CLOCK]);
        $url = $this->url($integration->id);

        // 信頼していないOAuth2クライアントは更新系を拡大できない。
        $this->asSession($owner)->patchJson($url, ['scopes' => [self::PROFILE, self::READ, self::CLOCK]])
            ->assertStatus(422)->assertJsonValidationErrors('scopes');
        $this->assertSame(0, $this->scopesChangedCount());

        // 自分の連携のクライアントを信頼すると拡大できる(信頼は全ユーザーが変更できる)。
        $this->asSession($owner)->postJson('/api/oauth-clients/client-1/trust')->assertOk()->assertJsonPath('data.trusted', true);
        $this->asSession($owner)->patchJson($url, ['scopes' => [self::PROFILE, self::READ, self::CLOCK]])->assertOk();

        // 信頼を解除すると、更新系の拡大はできなくなる。縮小は常に可。
        $this->asSession($owner)->deleteJson('/api/oauth-clients/client-1/trust')->assertOk()->assertJsonPath('data.trusted', false);
        $this->asSession($owner)->patchJson($url, ['scopes' => [self::PROFILE, self::READ]])->assertOk();
        $this->asSession($owner)->patchJson($url, ['scopes' => [self::PROFILE, self::READ, self::CLOCK]])
            ->assertStatus(422)->assertJsonValidationErrors('scopes');
    }

    public function test_a_blocked_oauth_client_cannot_be_expanded_even_when_trusted_and_unblocking_restores_it(): void
    {
        $owner = User::factory()->create();
        $admin = User::factory()->create();
        $this->assignRole($admin, Role::query()->firstOrCreate(['code' => Role::ADMIN], ['name' => 'Admin']));
        ['integration' => $integration] = $this->mcp($owner, [self::PROFILE], verified: true, claimScopes: [self::PROFILE, self::READ, self::CLOCK]);
        $url = $this->url($integration->id);

        $this->asSession($admin)->postJson('/api/admin/oauth-clients/client-1/block')->assertOk()->assertJsonPath('data.blocked', true);

        // ブロック中は、信頼済みでも、読み取り・更新系のどちらも拡大できない。
        $this->asSession($owner)->patchJson($url, ['scopes' => [self::PROFILE, self::READ]])->assertStatus(422)->assertJsonValidationErrors('scopes');
        $this->asSession($owner)->patchJson($url, ['scopes' => [self::PROFILE, self::CLOCK]])->assertStatus(422)->assertJsonValidationErrors('scopes');
        $this->assertSame(0, $this->scopesChangedCount());

        $this->asSession($admin)->deleteJson('/api/admin/oauth-clients/client-1/block')->assertOk()->assertJsonPath('data.blocked', false);
        $this->asSession($owner)->patchJson($url, ['scopes' => [self::PROFILE, self::CLOCK]])->assertOk();
    }

    public function test_an_mcp_client_cannot_be_expanded_beyond_the_scopes_it_claimed(): void
    {
        $owner = User::factory()->create();
        ['integration' => $integration] = $this->mcp($owner, [self::PROFILE], verified: true, claimScopes: [self::PROFILE, self::READ]);

        $this->asSession($owner)->patchJson($this->url($integration->id), ['scopes' => [self::PROFILE, self::CLOCK]])
            ->assertStatus(422)->assertJsonValidationErrors('scopes');
        $this->asSession($owner)->patchJson($this->url($integration->id), ['scopes' => [self::PROFILE, self::READ]])->assertOk();
    }

    public function test_an_owner_without_the_feature_or_permission_cannot_expand_an_mcp_client_to_it(): void
    {
        // 役割の無い所有者(Sanctum::actingAsは社員の基本ロールを付与しない)は、打刻のPermissionを持たない。
        $owner = User::factory()->create();
        ['integration' => $integration] = $this->mcp($owner, [self::PROFILE], verified: true, claimScopes: [self::PROFILE, self::CLOCK]);
        Sanctum::actingAs($owner, ['*']);

        $this->patchJson($this->url($integration->id), ['scopes' => [self::PROFILE, self::CLOCK]])
            ->assertStatus(422)->assertJsonValidationErrors('scopes');
        $this->assertSame(0, $this->scopesChangedCount());
    }

    public function test_a_legacy_mcp_link_without_claim_scopes_cannot_be_expanded_but_can_be_shrunk(): void
    {
        $owner = User::factory()->create();
        ['integration' => $integration] = $this->mcp($owner, [self::PROFILE, self::READ], verified: true, claimScopes: [self::PROFILE, self::READ, self::CLOCK]);

        // 追加項目が無い時代のregisteredイベントに書き換える。
        $row = DB::table('stored_events')->where('event_class', 'application_integration.registered')->first();
        $payload = json_decode($row->event_properties, true);
        unset($payload['clientId'], $payload['preRegistered'], $payload['claimScopes']);
        DB::table('stored_events')->where('id', $row->id)->update(['event_properties' => json_encode($payload)]);

        $this->asSession($owner)->patchJson($this->url($integration->id), ['scopes' => [self::PROFILE, self::READ, self::CLOCK]])
            ->assertStatus(422)->assertJsonValidationErrors('scopes');
        $this->asSession($owner)->patchJson($this->url($integration->id), ['scopes' => [self::PROFILE]])->assertOk();
    }

    public function test_a_reissue_after_the_change_issues_the_new_scopes(): void
    {
        $owner = User::factory()->create();
        ['integration' => $integration] = $this->personal($owner, [self::PROFILE, self::READ, self::CLOCK]);

        $this->asSession($owner)->patchJson($this->url($integration->id), ['scopes' => [self::PROFILE, self::READ]])->assertOk();
        $reissued = $this->asSession($owner)->postJson("/api/users/me/integrations/{$integration->id}/reissue")->assertOk();

        $this->assertSame($this->sorted([self::PROFILE, self::READ]), $this->abilities($integration));
        $newToken = PersonalAccessToken::findToken($reissued->json('token'));
        $this->assertSame($this->sorted([self::PROFILE, self::READ]), $this->sorted($newToken->abilities));
    }

    public function test_a_limited_token_cannot_change_its_own_scopes(): void
    {
        $owner = User::factory()->create();
        ['integration' => $integration, 'token' => $token] = $this->personal($owner, [self::PROFILE, self::READ]);

        $this->asToken($token)->patchJson($this->url($integration->id), ['scopes' => [self::PROFILE, self::READ, self::CLOCK]])
            ->assertForbidden();
        $this->assertSame(0, $this->scopesChangedCount());
        $this->assertSame($this->sorted([self::PROFILE, self::READ]), $this->abilities($integration));
    }

    public function test_the_change_is_recorded_with_the_actor_and_the_previous_scopes(): void
    {
        $owner = User::factory()->create();
        $admin = User::factory()->create();
        $this->assignRole($admin, Role::query()->firstOrCreate(['code' => Role::ADMIN], ['name' => 'Admin']));
        ['integration' => $integration] = $this->personal($owner, [self::PROFILE, self::READ, self::CLOCK]);

        $this->asSession($admin)->patchJson($this->url($integration->id), ['scopes' => [self::PROFILE, self::READ]])->assertOk();

        $this->assertSame(1, $this->scopesChangedCount());
        $event = DB::table('stored_events')->where('event_class', 'application_integration.scopes_changed')->first();
        $payload = json_decode($event->event_properties, true);
        $this->assertSame($admin->id, $payload['changedByUserId']);
        $this->assertNull($payload['operationRoute']);
        $this->assertSame($this->sorted([self::PROFILE, self::READ, self::CLOCK]), $this->sorted($payload['previousScopes']));
        $this->assertSame($this->sorted([self::PROFILE, self::READ]), $this->sorted($payload['scopes']));
    }

    public function test_the_integration_list_tells_whether_write_scopes_can_be_granted(): void
    {
        $owner = User::factory()->create();
        $personal = $this->personal($owner, [self::PROFILE])['integration'];
        $unverified = $this->mcp($owner, [self::PROFILE], verified: false, claimScopes: [self::PROFILE, self::CLOCK], clientId: 'client-u')['integration'];
        $verified = $this->mcp($owner, [self::PROFILE], verified: true, claimScopes: [self::PROFILE, self::CLOCK], clientId: 'client-v')['integration'];
        $legacy = $this->register($owner, IntegrationClientType::MCP_CLIENT, [self::PROFILE])['integration'];

        $rows = collect($this->asSession($owner)->getJson('/api/users/me/integrations')->assertOk()->json())->keyBy('id');

        $this->assertTrue($rows[$personal->id]['allows_write_scopes']);
        $this->assertFalse($rows[$unverified->id]['allows_write_scopes']);
        $this->assertTrue($rows[$verified->id]['allows_write_scopes']);
        $this->assertFalse($rows[$legacy->id]['allows_write_scopes']);
    }

    public function test_a_trusted_mcp_client_allows_write_scopes_in_the_list_and_the_row_carries_the_client_state(): void
    {
        $owner = User::factory()->create();
        $untrusted = $this->mcp($owner, [self::PROFILE], verified: false, claimScopes: [self::PROFILE, self::CLOCK], clientId: 'client-c')['integration'];
        $personal = $this->personal($owner, [self::PROFILE])['integration'];
        $this->asSession($owner)->postJson('/api/oauth-clients/client-c/trust')->assertOk();

        $rows = collect($this->asSession($owner)->getJson('/api/users/me/integrations')->assertOk()->json())->keyBy('id');

        $this->assertTrue($rows[$untrusted->id]['allows_write_scopes']);
        $this->assertSame('client-c', $rows[$untrusted->id]['oauth_client']['client_id']);
        $this->assertTrue($rows[$untrusted->id]['oauth_client']['trusted']);
        $this->assertSame('manual', $rows[$untrusted->id]['oauth_client']['trust_basis']);
        $this->assertFalse($rows[$untrusted->id]['oauth_client']['blocked']);
        $this->assertNull($rows[$personal->id]['oauth_client']);
    }

    /*
     * 新しい読み取りスコープ(notifications:self:read・tasks:self:read)。Feature・Permissionは要求しない(全員)。
     * 根拠: docs/changesets/20261221-my-overview-and-leave-coverage/spec.md §4.1・§4.2。
     */
    private const NOTIFICATIONS = IntegrationScopeType::NOTIFICATIONS_SELF_READ;

    private const TASKS = IntegrationScopeType::TASKS_SELF_READ;

    public function test_the_owner_adds_the_new_read_scopes_to_an_existing_integration_and_the_token_follows(): void
    {
        // 役割の無い利用者(Featureを持たない)でも、新スコープは拡大できる(要求するFeature・Permissionが無い)。
        $owner = User::factory()->create();
        ['integration' => $integration] = $this->personal($owner, [self::PROFILE, self::READ]);

        $this->asSession($owner)->patchJson($this->url($integration->id), ['scopes' => [self::READ, self::NOTIFICATIONS, self::TASKS]])->assertOk();

        $this->assertSame($this->sorted([self::PROFILE, self::READ, self::NOTIFICATIONS, self::TASKS]), $this->storedScopes($integration->id));
        $this->assertSame($this->sorted([self::PROFILE, self::READ, self::NOTIFICATIONS, self::TASKS]), $this->abilities($integration));
    }

    public function test_an_administrator_cannot_expand_an_integration_to_the_new_read_scopes(): void
    {
        $owner = User::factory()->create();
        $admin = User::factory()->create();
        $this->assignRole($admin, Role::query()->firstOrCreate(['code' => Role::ADMIN], ['name' => 'Admin']));
        ['integration' => $integration] = $this->personal($owner, [self::PROFILE]);

        $this->asSession($admin)->patchJson($this->url($integration->id), ['scopes' => [self::PROFILE, self::NOTIFICATIONS]])->assertForbidden();
        $this->asSession($admin)->patchJson($this->url($integration->id), ['scopes' => [self::PROFILE, self::TASKS]])->assertForbidden();

        $this->assertSame($this->sorted([self::PROFILE]), $this->storedScopes($integration->id));
        $this->assertSame($this->sorted([self::PROFILE]), $this->abilities($integration));
    }

    public function test_an_mcp_client_can_be_expanded_to_the_new_read_scopes_only_when_it_claimed_them(): void
    {
        $owner = User::factory()->create();
        ['integration' => $integration] = $this->mcp($owner, [self::PROFILE], verified: true, claimScopes: [self::PROFILE, self::NOTIFICATIONS]);

        // 要求の範囲外(tasks:self:readは申告されていない)は422。
        $this->asSession($owner)->patchJson($this->url($integration->id), ['scopes' => [self::PROFILE, self::TASKS]])
            ->assertStatus(422)->assertJsonValidationErrors('scopes');
        // 申告した範囲内は拡大できる(Feature・Permissionを持たない所有者でも可)。
        $this->asSession($owner)->patchJson($this->url($integration->id), ['scopes' => [self::PROFILE, self::NOTIFICATIONS]])->assertOk();

        $this->assertSame($this->sorted([self::PROFILE, self::NOTIFICATIONS]), $this->storedScopes($integration->id));
    }
}
