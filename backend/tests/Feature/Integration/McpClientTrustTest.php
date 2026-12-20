<?php

namespace Tests\Feature\Integration;

use App\Domain\EventSourcing\Rebuild\ReadModelRebuilder;
use App\Models\IntegrationScopeType;
use App\Models\McpTrustedClient;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsMcpLinkRequests;
use Tests\TestCase;

/**
 * UC-I005: 管理者がMCPクライアントを組織として認定する(許可画面からの認定・認定API・管理画面の一覧と解除)。
 * docs/changesets/20261220-trusted-mcp-clients の受け入れ条件・決定6〜10。
 */
class McpClientTrustTest extends TestCase
{
    use BuildsMcpLinkRequests;
    use RefreshDatabase;

    private const CERTIFY_URL = '/api/users/me/integrations/mcp-link-requests/certify';

    private const SHOW_URL = '/api/users/me/integrations/mcp-link-requests';

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureMcpLink();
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

    /** 権限の無い一般社員(Employeeの基本ロールのみ)。 */
    private function employee(): User
    {
        return User::factory()->create(['name' => '一般 太郎']);
    }

    /** 役割の無い利用者(本人の勤怠のPermissionも無い)。 */
    private function bareUser(): User
    {
        return User::factory()->create(['name' => '無権限 次郎']);
    }

    private function eventCount(string $eventClass): int
    {
        return DB::table('stored_events')->where('event_class', $eventClass)->count();
    }

    private function certify(User $user, array $claims = [])
    {
        return $this->actingAs($user)->postJson(self::CERTIFY_URL, ['request' => $this->mcpLinkRequest($claims)]);
    }

    /** @return array<string, mixed> */
    private function show(User $user, array $claims = []): array
    {
        return $this->actingAs($user)->getJson(self::SHOW_URL.'?request='.urlencode($this->mcpLinkRequest($claims)))
            ->assertOk()->json('data');
    }

    private function authorize(User $user, array $scopes, array $claims = [])
    {
        return $this->actingAs($user)->postJson('/api/users/me/integrations/mcp-link-codes', [
            'request' => $this->mcpLinkRequest($claims),
            'scopes' => $scopes,
        ]);
    }

    private const WRITE_SCOPES = [IntegrationScopeType::PROFILE_SELF_READ, IntegrationScopeType::ATTENDANCE_SELF_CLOCK];

    public function test_certifying_is_refused_without_the_trust_permission(): void
    {
        $this->certify($this->employee())->assertForbidden();

        $this->assertSame(0, $this->eventCount('mcp_client.trusted'));
        $this->assertSame(0, McpTrustedClient::query()->count());
    }

    public function test_an_admin_certifies_the_client_of_the_signed_request_and_the_event_records_the_actor(): void
    {
        $admin = $this->admin();

        $this->certify($admin)->assertOk()
            ->assertJsonPath('data.client_id', 'client-1')
            ->assertJsonPath('data.certified', true);

        $row = McpTrustedClient::query()->findOrFail('client-1');
        $this->assertSame('Claude', $row->client_name);
        $this->assertSame('claude.ai', $row->redirect_host);
        $this->assertSame($admin->id, $row->trusted_by_user_id);
        $this->assertSame('管理 花子', $row->trusted_by_user_name);

        $payload = json_decode(DB::table('stored_events')->where('event_class', 'mcp_client.trusted')->value('event_properties'), true);
        $this->assertSame('client-1', $payload['clientId']);
        $this->assertSame($admin->id, $payload['trustedByUserId']);
        $this->assertSame('管理 花子', $payload['trustedByUserName']);
    }

    public function test_certification_applies_only_to_the_client_id_of_the_signed_request(): void
    {
        $admin = $this->admin();
        $this->certify($admin)->assertOk();

        // 別のクライアントのJWTは、そのclient_idだけを認定する(画面の名前・ホストはJWTのクレームに一致する)。
        $this->certify($admin, ['client_id' => 'client-2', 'client_name' => 'Other', 'redirect_host' => 'other.example.test'])
            ->assertOk()->assertJsonPath('data.client_id', 'client-2');

        $this->assertSame(['client-1', 'client-2'], McpTrustedClient::query()->orderBy('client_id')->pluck('client_id')->all());
        $this->assertSame('other.example.test', McpTrustedClient::query()->findOrFail('client-2')->redirect_host);
    }

    public function test_certification_rejects_bad_signature_expired_request_and_disallowed_callback(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->postJson(self::CERTIFY_URL, ['request' => $this->mcpLinkRequest([], 'wrong-key-0123456789abcdef0123456789')])
            ->assertStatus(422)->assertJsonValidationErrors('request');
        $this->certify($admin, ['exp' => time() - 10])->assertStatus(422)->assertJsonValidationErrors('request');
        $this->certify($admin, ['callback' => 'https://evil.example.test/cb'])->assertStatus(422)->assertJsonValidationErrors('request');

        $this->assertSame(0, $this->eventCount('mcp_client.trusted'));
        $this->assertSame(0, McpTrustedClient::query()->count());
    }

    public function test_certifying_does_not_consume_the_nonce_so_the_same_request_can_still_be_authorized(): void
    {
        $admin = $this->admin();

        // 認定の前は未検証のクライアントに更新系は許可されない。
        $this->authorize($admin, self::WRITE_SCOPES, ['verified' => false])->assertStatus(422)->assertJsonValidationErrors('scopes');

        $this->certify($admin, ['verified' => false])->assertOk();

        // 同じJWT(nonce)で、認定後に更新系を許可できる。
        $this->authorize($admin, self::WRITE_SCOPES, ['verified' => false])->assertCreated();
    }

    public function test_after_the_screen_was_shown_a_removed_certification_denies_the_write_scopes_at_authorization(): void
    {
        $admin = $this->admin();
        $claims = ['verified' => false, 'nonce' => $this->mcpNonce('b')];

        $this->certify($admin)->assertOk();
        $shown = $this->show($admin, $claims);
        $this->assertTrue($shown['verified']);
        $this->assertTrue($shown['certified_by_org']);

        // 画面を表示した後に解除されたら、許可の時点で更新系は拒否される(TOCTOU)。
        $this->actingAs($admin)->postJson('/api/admin/mcp-clients/client-1/uncertify')->assertNoContent();

        $this->authorize($admin, self::WRITE_SCOPES, $claims)->assertStatus(422)->assertJsonValidationErrors('scopes');
        $this->assertFalse($this->show($admin, $claims)['verified']);
    }

    public function test_a_certified_client_does_not_widen_the_permissions_of_the_user_who_authorizes(): void
    {
        $this->certify($this->admin())->assertOk();

        // 認定済みでも、本人の権限の範囲で選ぶ(勤怠のPermissionが無い利用者は打刻のスコープを許可されない)。
        $user = $this->bareUser();
        Sanctum::actingAs($user, ['*']);
        $shown = $this->getJson(self::SHOW_URL.'?request='.urlencode($this->mcpLinkRequest()))->assertOk()->json('data');
        $this->assertTrue($shown['verified']);
        $this->assertFalse($shown['can_certify']);

        $this->postJson('/api/users/me/integrations/mcp-link-codes', [
            'request' => $this->mcpLinkRequest(),
            'scopes' => self::WRITE_SCOPES,
        ])->assertStatus(422)->assertJsonValidationErrors('scopes');
    }

    public function test_certifying_twice_records_one_event_and_removing_is_idempotent(): void
    {
        $admin = $this->admin();

        $this->certify($admin)->assertOk();
        $this->certify($admin)->assertOk();
        $this->assertSame(1, $this->eventCount('mcp_client.trusted'));

        $this->actingAs($admin)->postJson('/api/admin/mcp-clients/client-1/uncertify')->assertNoContent();
        $this->actingAs($admin)->postJson('/api/admin/mcp-clients/client-1/uncertify')->assertNoContent();
        // 認定したことのないクライアントの解除も、204で何もしない。
        $this->actingAs($admin)->postJson('/api/admin/mcp-clients/unknown-client/uncertify')->assertNoContent();

        $this->assertSame(1, $this->eventCount('mcp_client.untrusted'));
        $this->assertSame(0, McpTrustedClient::query()->count());
    }

    public function test_the_consent_screen_shows_who_can_certify_and_whether_it_is_certified(): void
    {
        $employee = $this->employee();
        $admin = $this->admin();

        // mcpの印は未検証(verified=false)のクライアントで、認定の有無と権限による表示を見る。
        $forEmployee = $this->show($employee, ['verified' => false]);
        $this->assertFalse($forEmployee['verified']);
        $this->assertFalse($forEmployee['certified_by_org']);
        $this->assertFalse($forEmployee['can_certify']);
        $this->assertNull($forEmployee['pending_trust_request']);

        $forAdmin = $this->show($admin, ['verified' => false]);
        $this->assertTrue($forAdmin['can_certify']);
        $this->assertFalse($forAdmin['certified_by_org']);

        // mcpが検証済みと署名したクライアントは、認定の有無に関わらず検証済み。認定済みは認定ボタンを出さない。
        $this->assertTrue($this->show($employee, ['verified' => true])['verified']);
        $this->certify($admin)->assertOk();
        $afterCertify = $this->show($admin, ['verified' => false]);
        $this->assertTrue($afterCertify['verified']);
        $this->assertTrue($afterCertify['certified_by_org']);
        $this->assertFalse($afterCertify['can_certify']);
    }

    public function test_admins_can_list_certified_clients_and_employees_cannot(): void
    {
        $admin = $this->admin();
        $this->certify($admin)->assertOk();

        $this->actingAs($admin)->getJson('/api/admin/mcp-clients/certified')->assertOk()
            ->assertJsonPath('data.0.client_id', 'client-1')
            ->assertJsonPath('data.0.client_name', 'Claude')
            ->assertJsonPath('data.0.redirect_host', 'claude.ai')
            ->assertJsonPath('data.0.trusted_by_user_id', $admin->id)
            ->assertJsonPath('data.0.trusted_by_user_name', '管理 花子')
            ->assertJsonStructure(['data' => [['client_id', 'client_name', 'redirect_host', 'trusted_by_user_id', 'trusted_by_user_name', 'trusted_at']]]);

        $employee = $this->employee();
        $this->actingAs($employee)->getJson('/api/admin/mcp-clients/certified')->assertForbidden();
        $this->actingAs($employee)->postJson('/api/admin/mcp-clients/client-1/uncertify')->assertForbidden();
        $this->assertSame(0, $this->eventCount('mcp_client.untrusted'));
        $this->assertSame(1, McpTrustedClient::query()->count());
    }
}
