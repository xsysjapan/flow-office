<?php

namespace Tests\Feature\Integration;

use App\Models\IntegrationScopeType;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\BuildsMcpLinkRequests;
use Tests\TestCase;

/**
 * 自動信頼ルールの一覧の`first_client`(きっかけのクライアントと、その登録経路 admin/pre_registered/dcr。
 * docs/changesets/20261227-oauth-client-trust 追補2026-12-28)。
 */
class OAuthAutoTrustRuleFirstClientTest extends TestCase
{
    use BuildsMcpLinkRequests;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureMcpLink();
    }

    private function admin(): User
    {
        $admin = User::factory()->create(['name' => '管理 花子']);
        $this->assignRole($admin, Role::query()->firstOrCreate(['code' => Role::ADMIN], ['name' => 'Admin']));

        return $admin;
    }

    private function employee(): User
    {
        $user = User::factory()->create(['name' => '一般 太郎']);
        $this->assignRole($user, Role::query()->firstOrCreate(['code' => Role::EMPLOYEE], ['name' => 'Employee', 'is_system' => true, 'status' => 'active']));

        return $user;
    }

    private function authorize(User $user, string $clientId, string $url, bool $verified): void
    {
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $this->actingAs($user)->postJson('/api/users/me/integrations/mcp-link-codes', [
            'request' => $this->mcpLinkRequest([
                'client_id' => $clientId, 'client_name' => 'Client '.$clientId, 'verified' => $verified,
                'redirect_uris' => [$url], 'nonce' => substr(str_pad(md5($clientId), 32, 'x'), 0, 32),
            ]),
            'scopes' => [IntegrationScopeType::PROFILE_SELF_READ],
        ])->assertCreated();
    }

    /** @return array<string, array<string, mixed>> redirect_urlごとの行 */
    private function rules(User $admin): array
    {
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $rows = $this->actingAs($admin)->getJson('/api/admin/oauth-auto-trust-rules')->assertOk()->json('data');

        return collect($rows)->keyBy('redirect_url')->all();
    }

    public function test_first_client_shows_the_registration_route_for_dcr_pre_registered_and_admin_registered_clients(): void
    {
        config(['mcp_admin.base_url' => 'https://mcp.test/mcp', 'mcp_admin.shared_secret' => 'mcp-admin-shared-secret-for-test-0123456789']);
        $admin = $this->admin();
        $user = $this->employee();

        // 管理者登録(mcpの登録APIは差し替える)。
        Http::fake(['*' => Http::response([
            'client_id' => 'client-admin', 'name' => 'Admin Client', 'redirect_uris' => ['https://admin.example.test/cb'],
            'is_confidential' => false, 'token_endpoint_auth_method' => 'none', 'registration_type' => 'pre_registered',
            'created_at' => '2026-12-28T10:00:00+00:00', 'client_secret' => null,
        ], 201)]);
        $this->actingAs($admin)->postJson('/api/admin/oauth-clients', [
            'name' => 'Admin Client', 'redirect_uris' => ['https://admin.example.test/cb'], 'is_confidential' => false,
        ])->assertCreated();

        // 事前登録(署名クレームverified)と動的登録(DCR)の初回の許可。
        $this->authorize($user, 'client-pre', 'https://pre.example.test/cb', true);
        $this->authorize($user, 'client-dcr', 'https://dcr.example.test/cb', false);

        $rules = $this->rules($admin);
        $this->assertSame(['client_id' => 'client-admin', 'name' => 'Admin Client', 'registered_via' => 'admin'], $rules['https://admin.example.test/cb']['first_client']);
        $this->assertSame('client-pre', $rules['https://pre.example.test/cb']['first_client']['client_id']);
        $this->assertSame('pre_registered', $rules['https://pre.example.test/cb']['first_client']['registered_via']);
        $this->assertSame('client-dcr', $rules['https://dcr.example.test/cb']['first_client']['client_id']);
        $this->assertSame('dcr', $rules['https://dcr.example.test/cb']['first_client']['registered_via']);
        $this->assertSame('auto', $rules['https://dcr.example.test/cb']['source']);
    }

    public function test_a_manually_registered_rule_has_no_first_client_and_the_store_response_has_the_same_shape(): void
    {
        $admin = $this->admin();

        $created = $this->actingAs($admin)->postJson('/api/admin/oauth-auto-trust-rules', [
            'redirect_url' => 'https://manual.example.test/cb', 'label' => '手動',
        ])->assertCreated();
        $this->assertArrayHasKey('first_client', $created->json('data'));
        $this->assertNull($created->json('data.first_client'));

        $this->assertNull($this->rules($admin)['https://manual.example.test/cb']['first_client']);
    }

    public function test_first_client_is_null_when_the_client_is_not_in_the_client_states(): void
    {
        $admin = $this->admin();
        $this->authorize($this->employee(), 'client-gone', 'https://gone.example.test/cb', false);
        $this->assertNotNull($this->rules($admin)['https://gone.example.test/cb']['first_client']);

        DB::table('oauth_client_states')->where('client_id', 'client-gone')->delete();

        $row = $this->rules($admin)['https://gone.example.test/cb'];
        $this->assertNull($row['first_client']);
        $this->assertSame('auto', $row['source']);
    }
}
