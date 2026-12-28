<?php

namespace Tests\Feature\Integration;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\Integration\Commands\DisableIntegration;
use App\Domain\Integration\Support\OAuthRedirectUrl;
use App\Models\ApplicationIntegration;
use App\Models\IntegrationScopeType;
use App\Models\McpLinkCode;
use App\Models\OAuthAutoTrustRule;
use App\Models\OAuthClientState;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsMcpLinkRequests;
use Tests\TestCase;

/**
 * OAuth2クライアントの信頼・ブロック・自動信頼ルールのシナリオ(docs/changesets/20261227-oauth-client-trust 受け入れ条件)。
 * 初回の許可(DCR相当)から、ルールの評価・自動作成・利用者の信頼・管理者のブロック・連携の呼び出しまでを、UIなしで通して確かめる(domain-test)。
 */
class OAuthClientTrustScenarioTest extends TestCase
{
    use BuildsMcpLinkRequests;
    use RefreshDatabase;

    private const URL_A = 'https://agent.meta.ai/api/hatch/oauth/callback';

    private const URL_B = 'https://agent.meta.ai/api/other/callback';

    private const CLOCK = IntegrationScopeType::ATTENDANCE_SELF_CLOCK;

    private const PROFILE = IntegrationScopeType::PROFILE_SELF_READ;

    protected function setUp(): void
    {
        parent::setUp();
        // スロットルの回数は、利用者IDが同じ別のテストから持ち越さない。
        \Illuminate\Support\Facades\Cache::flush();
        $this->configureMcpLink();
    }

    private function admin(): User
    {
        $admin = User::factory()->create(['name' => '管理 花子']);
        $this->assignRole($admin, Role::query()->firstOrCreate(['code' => Role::ADMIN], ['name' => 'Admin']));

        return $admin;
    }

    private function employee(string $name = '一般 太郎'): User
    {
        $user = User::factory()->create(['name' => $name]);
        $this->assignRole($user, Role::query()->firstOrCreate(['code' => Role::EMPLOYEE], ['name' => 'Employee', 'is_system' => true, 'status' => 'active']));

        return $user;
    }

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        return $this->actingAs($user);
    }

    private function events(string $eventClass, ?string $aggregate = null): int
    {
        $query = DB::table('stored_events')->where('event_class', $eventClass);
        if ($aggregate !== null) {
            $query->where('aggregate_uuid', $aggregate);
        }

        return $query->count();
    }

    private function state(string $clientId = 'client-1'): ?OAuthClientState
    {
        return OAuthClientState::query()->whereKey($clientId)->first();
    }

    private function rule(string $url): ?OAuthAutoTrustRule
    {
        return OAuthAutoTrustRule::query()->whereKey(OAuthRedirectUrl::ruleId($url))->first();
    }

    private function adminRule(User $admin, string $url, bool $trusted = true, string $policy = 'rotate'): void
    {
        $this->as($admin)->postJson('/api/admin/oauth-auto-trust-rules', [
            'redirect_url' => $url, 'label' => 'ルール', 'initial_trusted' => $trusted, 'initial_refresh_token_policy' => $policy,
        ])->assertCreated();
    }

    /**
     * 署名付きrequestで許可する(初回の許可。DCRで登録されたクライアントの最初の連携)。
     *
     * @param  array<string, mixed>  $claims
     * @param  array<int, string>  $scopes
     */
    private function authorize(User $user, array $claims = [], array $scopes = [self::PROFILE])
    {
        $claims = array_merge(['verified' => false, 'redirect_uris' => [self::URL_A], 'nonce' => str_repeat('a', 32)], $claims);

        return $this->as($user)->postJson('/api/users/me/integrations/mcp-link-codes', [
            'request' => $this->mcpLinkRequest($claims),
            'scopes' => $scopes,
        ]);
    }

    /** @return array{token: string, integration_id: string} */
    private function link(User $user, array $claims = [], array $scopes = [self::PROFILE]): array
    {
        $claims = array_merge(['nonce' => str_repeat(chr(97 + random_int(0, 25)), 16).bin2hex(random_bytes(8))], $claims);
        $response = $this->authorize($user, $claims, $scopes)->assertCreated();
        $code = $this->codeFromRedirect($response->json('data.redirect_url'));
        $this->app['auth']->forgetGuards();
        $data = $this->flushHeaders()->postJson('/api/integrations/mcp-link/exchange', [
            'code' => $code, 'nonce' => $claims['nonce'],
        ], ['X-Mcp-Link-Secret' => self::MCP_SHARED_SECRET])->assertOk()->json('data');

        return ['token' => $data['token'], 'integration_id' => $data['integration_id']];
    }

    private function callWith(string $token): \Illuminate\Testing\TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->flushHeaders()->withToken($token)->getJson('/api/access/me');
    }

    // ------------------------------------------------------------ 初回の記録と自動信頼ルール(受け入れ条件3・4・5・6)

    public function test_the_first_authorization_with_a_trusted_rule_records_the_client_as_trusted_by_the_rule(): void
    {
        $this->adminRule($this->admin(), self::URL_A, true, 'reuse');
        $user = $this->employee();

        $this->authorize($user, [], [self::PROFILE, self::CLOCK])->assertCreated();

        $state = $this->state();
        $this->assertTrue($state->trusted);
        $this->assertSame('rule', $state->trust_basis);
        $this->assertSame('reuse', $state->refresh_token_policy);
        $this->assertSame([['redirect_url' => self::URL_A, 'label' => 'ルール']], $state->rule_snapshots);
        $this->assertSame(1, $this->events('oauth_client.recorded', 'client-1'));
        // 既にルールがあるURLのルールは作り直さない。
        $this->assertSame(1, $this->events('oauth_auto_trust_rule.registered'));
    }

    public function test_the_first_authorization_without_a_rule_is_untrusted_creates_an_untrusted_rule_and_refuses_write_scopes(): void
    {
        $user = $this->employee();

        $this->authorize($user, [], [self::PROFILE, self::CLOCK])->assertStatus(422)->assertJsonValidationErrors('scopes');
        // 拒否された許可は連携を作らない。
        $this->assertSame(0, ApplicationIntegration::query()->count());

        $this->authorize($user, [], [self::PROFILE])->assertCreated();

        $state = $this->state();
        $this->assertFalse($state->trusted);
        $this->assertSame('none', $state->trust_basis);
        $this->assertSame('rotate', $state->refresh_token_policy);
        $rule = $this->rule(self::URL_A);
        $this->assertNotNull($rule);
        $this->assertSame('auto', $rule->source);
        $this->assertFalse($rule->initial_trusted);
        $this->assertSame('rotate', $rule->initial_refresh_token_policy);
        $this->assertNull($rule->created_by_user_id);
    }

    public function test_a_second_client_with_the_same_url_does_not_create_another_rule_and_stays_untrusted(): void
    {
        $user = $this->employee();
        $this->authorize($user)->assertCreated();
        $this->authorize($user, ['client_id' => 'client-2', 'nonce' => str_repeat('b', 32)])->assertCreated();

        $this->assertSame(1, $this->events('oauth_auto_trust_rule.registered'));
        $this->assertFalse($this->state('client-2')->trusted);
        $this->assertSame(1, $this->events('oauth_client.recorded', 'client-2'));
    }

    public function test_viewing_the_authorize_screen_records_nothing_and_predicts_the_rule_match(): void
    {
        $this->adminRule($this->admin(), self::URL_A);
        $user = $this->employee();

        $data = $this->as($user)->getJson('/api/users/me/integrations/mcp-link-requests?request='.urlencode($this->mcpLinkRequest(['verified' => false, 'redirect_uris' => [self::URL_A]])))
            ->assertOk()->json('data');

        $this->assertFalse($data['client_state']['recorded']);
        $this->assertTrue($data['client_state']['trusted']);
        $this->assertSame('matches', $data['client_state']['rule_match']);
        $this->assertTrue($data['is_client_trusted']);
        $this->assertSame([self::URL_A], $data['redirect_uris']);
        $this->assertNull($this->state());
        $this->assertSame(0, $this->events('oauth_client.recorded'));

        $data = $this->as($user)->getJson('/api/users/me/integrations/mcp-link-requests?request='.urlencode($this->mcpLinkRequest(['verified' => false, 'redirect_uris' => [self::URL_B]])))
            ->assertOk()->json('data');
        $this->assertSame('no_match', $data['client_state']['rule_match']);
        $this->assertFalse($data['is_client_trusted']);
        // 表示しただけではルールを作らない。
        $this->assertNull($this->rule(self::URL_B));
    }

    public function test_a_pre_registered_client_is_trusted_with_the_pre_registered_basis_regardless_of_rules(): void
    {
        $this->authorize($this->employee(), ['verified' => true], [self::PROFILE, self::CLOCK])->assertCreated();

        $state = $this->state();
        $this->assertTrue($state->trusted);
        $this->assertSame('pre_registered', $state->trust_basis);
        $this->assertSame('rotate', $state->refresh_token_policy);
    }

    public function test_every_url_must_match_a_trusted_rule_and_reuse_needs_every_rule_to_reuse(): void
    {
        $admin = $this->admin();
        $this->adminRule($admin, self::URL_A, true, 'reuse');
        $this->adminRule($admin, self::URL_B, true, 'rotate');
        $user = $this->employee();

        $this->authorize($user, ['client_id' => 'both', 'redirect_uris' => [self::URL_A, self::URL_B], 'nonce' => str_repeat('b', 32)])->assertCreated();
        $this->authorize($user, ['client_id' => 'partial', 'redirect_uris' => [self::URL_A, 'https://unknown.example.test/cb'], 'nonce' => str_repeat('c', 32)])->assertCreated();
        $this->authorize($user, ['client_id' => 'none', 'redirect_uris' => [], 'nonce' => str_repeat('d', 32)])->assertCreated();

        $this->assertTrue($this->state('both')->trusted);
        $this->assertSame('rotate', $this->state('both')->refresh_token_policy);
        $this->assertFalse($this->state('partial')->trusted);
        $this->assertFalse($this->state('none')->trusted);
    }

    public function test_changing_or_deleting_a_rule_later_does_not_change_recorded_clients(): void
    {
        $admin = $this->admin();
        $this->adminRule($admin, self::URL_A, true, 'reuse');
        $this->authorize($this->employee())->assertCreated();
        $ruleId = OAuthRedirectUrl::ruleId(self::URL_A);

        $this->as($admin)->patchJson("/api/admin/oauth-auto-trust-rules/{$ruleId}", ['initial_trusted' => false, 'initial_refresh_token_policy' => 'rotate'])->assertOk();
        $this->assertTrue($this->state()->trusted);
        $this->assertSame('reuse', $this->state()->refresh_token_policy);

        $this->as($admin)->deleteJson("/api/admin/oauth-auto-trust-rules/{$ruleId}")->assertNoContent();
        $this->assertTrue($this->state()->trusted);
        $this->assertSame('rule', $this->state()->trust_basis);
    }

    public function test_a_trusted_client_can_be_granted_write_scopes_and_an_untrusted_one_cannot_after_untrusting(): void
    {
        $this->adminRule($this->admin(), self::URL_A);
        $user = $this->employee();
        $this->grantSelfPermission($user, 'attendance.update');

        $this->authorize($user, [], [self::PROFILE, self::CLOCK])->assertCreated();
        $this->as($user)->deleteJson('/api/oauth-clients/client-1/trust')->assertOk();
        $this->authorize($user, ['nonce' => str_repeat('e', 32)], [self::PROFILE, self::CLOCK])->assertStatus(422);
    }

    // ------------------------------------------------------------ 利用者による信頼・リフレッシュトークンの更新方式(受け入れ条件7〜10)

    public function test_a_user_trusts_untrusts_and_changes_the_refresh_policy_of_a_client_they_are_linked_to(): void
    {
        $user = $this->employee('一般 太郎');
        $this->link($user);
        $other = $this->employee('別の人');

        $this->as($user)->postJson('/api/oauth-clients/client-1/trust')->assertOk()
            ->assertJsonPath('data.trusted', true)->assertJsonPath('data.trust_basis', 'manual')
            ->assertJsonPath('data.trusted_changed_by_name', '一般 太郎')->assertJsonPath('data.recorded', true);
        $this->assertNotNull($this->as($user)->postJson('/api/oauth-clients/client-1/trust')->json('data.trusted_changed_at'));
        $this->assertSame(1, $this->events('oauth_client.trusted'), '信頼済みへの再操作は記録しない');

        $this->as($user)->patchJson('/api/oauth-clients/client-1/refresh-policy', ['refresh_token_policy' => 'reuse'])->assertOk()
            ->assertJsonPath('data.refresh_token_policy', 'reuse');
        $this->as($user)->patchJson('/api/oauth-clients/client-1/refresh-policy', ['refresh_token_policy' => 'keep'])->assertStatus(422);

        $this->as($user)->deleteJson('/api/oauth-clients/client-1/trust')->assertOk()
            ->assertJsonPath('data.trusted', false)->assertJsonPath('data.trust_basis', 'manual');
        $this->assertSame('reuse', $this->state()->refresh_token_policy, '信頼の解除はリフレッシュトークンの更新方式を変えない');

        // 関係のない一般ユーザーは404(存在も教えない)。
        $this->as($other)->postJson('/api/oauth-clients/client-1/trust')->assertNotFound();
        $this->as($other)->deleteJson('/api/oauth-clients/client-1/trust')->assertNotFound();
        $this->as($other)->patchJson('/api/oauth-clients/client-1/refresh-policy', ['refresh_token_policy' => 'rotate'])->assertNotFound();
        $this->as($user)->postJson('/api/oauth-clients/nonexistent/trust')->assertNotFound();
    }

    public function test_a_user_can_trust_with_the_signed_request_before_linking_and_the_client_is_recorded_from_the_claims(): void
    {
        $user = $this->employee();
        $request = $this->mcpLinkRequest(['verified' => false, 'client_name' => 'Muse', 'redirect_uris' => [self::URL_B]]);

        $this->as($user)->postJson('/api/oauth-clients/client-1/trust', ['request' => $request])->assertOk()
            ->assertJsonPath('data.trusted', true)->assertJsonPath('data.client_name', 'Muse')
            ->assertJsonPath('data.redirect_uris.0', self::URL_B);

        $this->assertSame(1, $this->events('oauth_client.recorded', 'client-1'));
        $this->assertNotNull($this->rule(self::URL_B), '新しいURLの未信頼ルールが作られる');
        // 別のclient_idの署名requestでは操作できない。
        $this->as($user)->postJson('/api/oauth-clients/client-9/trust', ['request' => $request])->assertNotFound();
    }

    public function test_a_revoked_link_no_longer_gives_the_user_access_to_the_client(): void
    {
        $user = $this->employee();
        $linked = $this->link($user);
        $this->as($user)->postJson("/api/users/me/integrations/{$linked['integration_id']}/revoke")->assertOk();

        $this->as($user)->postJson('/api/oauth-clients/client-1/trust')->assertNotFound();
    }

    public function test_an_administrator_can_operate_every_client(): void
    {
        $this->link($this->employee());
        $admin = $this->admin();

        $this->as($admin)->postJson('/api/oauth-clients/client-1/trust')->assertOk()->assertJsonPath('data.trusted_changed_by_name', '管理 花子');
        $this->as($admin)->patchJson('/api/oauth-clients/client-1/refresh-policy', ['refresh_token_policy' => 'reuse'])->assertOk();
        $this->as($admin)->deleteJson('/api/oauth-clients/client-1/trust')->assertOk();
    }

    public function test_user_operations_are_throttled(): void
    {
        $user = $this->employee();
        $this->link($user);

        // 上限は1分10回(同じ`throttle:10,1`の経路と利用者単位で数える)。上限までは通り、超えたら429。
        $statuses = [];
        for ($i = 0; $i < 12; $i++) {
            $statuses[] = $this->as($user)->postJson('/api/oauth-clients/client-1/trust')->getStatusCode();
        }

        $this->assertSame(200, $statuses[0]);
        $this->assertContains(429, $statuses);
        $this->assertSame(429, end($statuses));
        $this->as($user)->postJson('/api/oauth-clients/client-1/trust')->assertStatus(429);
    }

    public function test_the_integration_list_and_the_link_requests_carry_the_client_state(): void
    {
        $user = $this->employee();
        $this->link($user, ['redirect_uris' => [self::URL_A]]);
        $this->as($user)->postJson('/api/oauth-clients/client-1/trust')->assertOk();

        $row = collect($this->as($user)->getJson('/api/users/me/integrations')->assertOk()->json())->first();
        $this->assertSame('client-1', $row['oauth_client']['client_id']);
        $this->assertTrue($row['oauth_client']['trusted']);
        $this->assertSame([self::URL_A], $row['oauth_client']['redirect_uris']);

        $info = $this->as($user)->getJson('/api/users/me/integrations/mcp-link-requests?request='.urlencode($this->mcpLinkRequest(['verified' => false, 'redirect_uris' => [self::URL_A]])))->assertOk()->json('data');
        $this->assertTrue($info['client_state']['recorded']);
        $this->assertTrue($info['is_client_trusted']);
        $this->assertFalse($info['is_client_blocked']);
        foreach (['certified_by_org', 'is_destination_trusted', 'verified', 'can_certify', 'pending_trust_request'] as $removed) {
            $this->assertArrayNotHasKey($removed, $info);
        }
    }

    // ------------------------------------------------------------ ブロック(受け入れ条件11〜14)

    public function test_only_an_administrator_with_the_trust_permission_can_block_and_the_state_is_independent_of_trust(): void
    {
        $user = $this->employee();
        $this->link($user);
        $admin = $this->admin();

        $this->as($user)->postJson('/api/admin/oauth-clients/client-1/block')->assertForbidden();
        $this->assertFalse($this->state()->blocked);

        $this->as($admin)->postJson('/api/admin/oauth-clients/client-1/block')->assertOk()
            ->assertJsonPath('data.blocked', true)->assertJsonPath('data.blocked_changed_by_name', '管理 花子')
            ->assertJsonPath('data.trusted', false);
        $this->as($admin)->postJson('/api/admin/oauth-clients/client-1/block')->assertOk();
        $this->assertSame(1, $this->events('oauth_client.blocked'));

        // ブロック中でも信頼は変更できる(別の軸)。
        $this->as($user)->postJson('/api/oauth-clients/client-1/trust')->assertOk()->assertJsonPath('data.blocked', true);

        $this->as($user)->deleteJson('/api/admin/oauth-clients/client-1/block')->assertForbidden();
        $this->as($admin)->deleteJson('/api/admin/oauth-clients/client-1/block')->assertOk()
            ->assertJsonPath('data.blocked', false)->assertJsonPath('data.trusted', true);
    }

    public function test_a_blocked_client_is_refused_for_calls_and_new_authorizations_and_unblocking_restores_it_without_relinking(): void
    {
        $user = $this->employee();
        $linked = $this->link($user);
        $admin = $this->admin();
        $this->callWith($linked['token'])->assertOk();

        $this->as($admin)->postJson('/api/admin/oauth-clients/client-1/block')->assertOk();

        $this->callWith($linked['token'])->assertForbidden()->assertJsonPath('error_code', 'client_blocked');
        $this->authorize($user, ['nonce' => str_repeat('z', 32)])->assertStatus(422)->assertJsonPath('error_code', 'client_blocked');
        // 連携そのものは失効せず残る。
        $this->assertSame('active', ApplicationIntegration::query()->findOrFail($linked['integration_id'])->status);

        $this->as($admin)->deleteJson('/api/admin/oauth-clients/client-1/block')->assertOk();
        $this->callWith($linked['token'])->assertOk();
    }

    public function test_blocking_takes_priority_over_disabling_and_the_two_are_independent(): void
    {
        $user = $this->employee();
        $linked = $this->link($user);
        $admin = $this->admin();
        app(CommandBus::class)->dispatch(new DisableIntegration(integrationId: $linked['integration_id'], disabledByUserId: $user->id));
        $this->callWith($linked['token'])->assertForbidden()->assertJsonPath('error_code', 'integration_disabled');

        $this->as($admin)->postJson('/api/admin/oauth-clients/client-1/block')->assertOk();
        $this->callWith($linked['token'])->assertForbidden()->assertJsonPath('error_code', 'client_blocked');

        $this->as($admin)->deleteJson('/api/admin/oauth-clients/client-1/block')->assertOk();
        $this->callWith($linked['token'])->assertForbidden()->assertJsonPath('error_code', 'integration_disabled');
    }

    public function test_the_blocked_and_disabled_responses_have_the_same_shape_and_carry_the_refresh_policy(): void
    {
        $user = $this->employee();
        $linked = $this->link($user);
        $admin = $this->admin();
        $this->as($user)->patchJson('/api/oauth-clients/client-1/refresh-policy', ['refresh_token_policy' => 'reuse'])->assertOk();

        $this->as($admin)->postJson('/api/admin/oauth-clients/client-1/block')->assertOk();
        $blocked = $this->callWith($linked['token'])->assertForbidden()->json();
        $this->assertEqualsCanonicalizing(['error_code', 'message', 'refresh_token_policy'], array_keys($blocked));
        $this->assertSame('reuse', $blocked['refresh_token_policy'], 'ブロック中もリフレッシュトークンの更新方式は変わらない');

        $this->as($admin)->deleteJson('/api/admin/oauth-clients/client-1/block')->assertOk();
        app(CommandBus::class)->dispatch(new DisableIntegration(integrationId: $linked['integration_id'], disabledByUserId: $user->id));
        $disabled = $this->callWith($linked['token'])->assertForbidden()->json();
        $this->assertEqualsCanonicalizing(['error_code', 'message', 'refresh_token_policy'], array_keys($disabled));
        $this->assertSame('reuse', $disabled['refresh_token_policy']);

        // 扱いを変えると、停止中の応答にも次から反映される。クライアント不明(client_idなし)の連携は null。
        $this->as($user)->patchJson('/api/oauth-clients/client-1/refresh-policy', ['refresh_token_policy' => 'rotate'])->assertOk();
        $this->assertSame('rotate', $this->callWith($linked['token'])->assertForbidden()->json('refresh_token_policy'));
    }

    public function test_deleting_a_blocked_client_still_revokes_its_integrations(): void
    {
        config(['mcp_admin.base_url' => 'https://mcp.test/mcp', 'mcp_admin.shared_secret' => str_repeat('s', 40)]);
        \Illuminate\Support\Facades\Http::fake(['*' => \Illuminate\Support\Facades\Http::response(null, 204)]);
        $user = $this->employee();
        $linked = $this->link($user);
        $admin = $this->admin();
        $this->as($admin)->postJson('/api/admin/oauth-clients/client-1/block')->assertOk();

        $this->as($admin)->deleteJson('/api/admin/oauth-clients/client-1')->assertNoContent();

        $this->assertSame('revoked', ApplicationIntegration::query()->findOrFail($linked['integration_id'])->status);
        $this->assertNull($this->state());
    }

    // ------------------------------------------------------------ 管理者の自動信頼ルールのAPI(受け入れ条件1・2・15)

    public function test_the_rule_api_registers_lists_updates_and_deletes_and_rejects_a_duplicate_url(): void
    {
        $admin = $this->admin();

        $this->as($admin)->postJson('/api/admin/oauth-auto-trust-rules', ['redirect_url' => self::URL_A, 'label' => 'Muse'])
            ->assertCreated()->assertJsonPath('data.initial_trusted', true)->assertJsonPath('data.initial_refresh_token_policy', 'rotate')
            ->assertJsonPath('data.source', 'admin')->assertJsonPath('data.created_by_user_name', '管理 花子');
        $this->as($admin)->postJson('/api/admin/oauth-auto-trust-rules', ['redirect_url' => 'HTTPS://Agent.Meta.AI/api/hatch/oauth/callback', 'label' => 'dup'])
            ->assertStatus(422)->assertJsonValidationErrors('redirect_url');

        $this->authorize($this->employee())->assertCreated();
        $list = $this->as($admin)->getJson('/api/admin/oauth-auto-trust-rules')->assertOk()->json('data');
        $this->assertCount(1, $list);
        $this->assertSame(1, $list[0]['client_count']);

        $ruleId = $list[0]['rule_id'];
        $this->as($admin)->patchJson("/api/admin/oauth-auto-trust-rules/{$ruleId}", ['initial_trusted' => false, 'initial_refresh_token_policy' => 'reuse'])
            ->assertOk()->assertJsonPath('data.initial_trusted', false)->assertJsonPath('data.initial_refresh_token_policy', 'reuse');
        $this->assertSame(1, $this->events('oauth_auto_trust_rule.initial_state_changed'));

        $this->as($admin)->deleteJson("/api/admin/oauth-auto-trust-rules/{$ruleId}")->assertNoContent();
        $this->assertNull($this->rule(self::URL_A));
        $this->as($admin)->deleteJson("/api/admin/oauth-auto-trust-rules/{$ruleId}")->assertNotFound();
        $this->as($admin)->patchJson("/api/admin/oauth-auto-trust-rules/{$ruleId}", ['initial_trusted' => true])->assertNotFound();
        // 削除したURLは再び登録できる。
        $this->adminRule($admin, self::URL_A);
    }

    public function test_the_rule_api_validates_the_url_and_rejects_others(): void
    {
        $admin = $this->admin();
        $cases = [
            'http' => 'http://agent.example.test/cb',
            'query' => 'https://agent.example.test/cb?x=1',
            'fragment' => 'https://agent.example.test/cb#x',
            'wildcard' => 'https://*.example.test/cb',
            'custom' => 'myapp://callback',
            'too long' => 'https://example.com/'.str_repeat('a', 2048),
        ];
        foreach ($cases as $name => $url) {
            $this->as($admin)->postJson('/api/admin/oauth-auto-trust-rules', ['redirect_url' => $url, 'label' => 'x'])
                ->assertStatus(422)->assertJsonValidationErrors('redirect_url');
        }
        $this->as($admin)->postJson('/api/admin/oauth-auto-trust-rules', ['redirect_url' => 'http://localhost:3000/cb', 'label' => 'dev'])->assertCreated();
        $this->as($admin)->postJson('/api/admin/oauth-auto-trust-rules', ['redirect_url' => self::URL_B, 'label' => ''])->assertStatus(422);
        $this->as($admin)->postJson('/api/admin/oauth-auto-trust-rules', ['redirect_url' => self::URL_B, 'label' => 'x', 'initial_refresh_token_policy' => 'keep'])->assertStatus(422);
        $this->assertSame(1, $this->events('oauth_auto_trust_rule.registered'));
    }

    public function test_ordinary_users_cannot_use_the_rule_api_and_viewing_creates_no_rule(): void
    {
        $user = $this->employee();

        $this->as($user)->getJson('/api/admin/oauth-auto-trust-rules')->assertForbidden();
        $this->as($user)->postJson('/api/admin/oauth-auto-trust-rules', ['redirect_url' => self::URL_A, 'label' => 'x'])->assertForbidden();
        $this->as($user)->patchJson('/api/admin/oauth-auto-trust-rules/'.OAuthRedirectUrl::ruleId(self::URL_A), ['initial_trusted' => true])->assertForbidden();
        $this->as($user)->deleteJson('/api/admin/oauth-auto-trust-rules/'.OAuthRedirectUrl::ruleId(self::URL_A))->assertForbidden();

        $this->as($this->admin())->getJson('/api/admin/oauth-auto-trust-rules')->assertOk()->assertJsonPath('data', []);
        $this->assertSame(0, $this->events('oauth_auto_trust_rule.registered'));
    }
}
