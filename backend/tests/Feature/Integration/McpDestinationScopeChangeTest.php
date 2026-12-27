<?php

namespace Tests\Feature\Integration;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\Integration\Commands\UntrustMcpDestination;
use App\Domain\Integration\Support\McpDestinationUri;
use App\Models\ApplicationIntegration;
use App\Models\IntegrationScopeType;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsMcpLinkRequests;
use Tests\TestCase;

/**
 * 許可する操作の拡大(UC-I007)の判定が、許可の時点と同じ接続先の判定を使うこと
 * (docs/changesets/20261227-trusted-destination。McpClientTrustPolicy::isDestinationTrusted を共用する)。
 * 接続先の認定で許可された連携は後から更新系を足せ、接続先の解除後は拒否され、接続先の記録が無い旧い連携は従来どおり拒否される。
 */
class McpDestinationScopeChangeTest extends TestCase
{
    use BuildsMcpLinkRequests;
    use RefreshDatabase;

    private const MUSE = 'https://agent.meta.ai/api/hatch/oauth/callback';

    private const CODES_URL = '/api/users/me/integrations/mcp-link-codes';

    private const DESTINATIONS_URL = '/api/admin/mcp-destinations';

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

    /** 参照系だけで連携を許可する(未検証のクライアント・接続先の記録は$redirectUrisのとおり)。 */
    private function authorizeReadOnly(User $user, string $clientId, ?array $redirectUris): ApplicationIntegration
    {
        $claims = ['client_id' => $clientId, 'verified' => false];
        if ($redirectUris !== null) {
            $claims['redirect_uris'] = $redirectUris;
        }

        $this->actingAs($user)->postJson(self::CODES_URL, [
            'request' => $this->mcpLinkRequest($claims),
            'scopes' => [IntegrationScopeType::PROFILE_SELF_READ, IntegrationScopeType::ATTENDANCE_SELF_READ],
        ])->assertCreated();

        return ApplicationIntegration::query()->where('client_id', $clientId)->firstOrFail();
    }

    /** @return TestResponse<JsonResponse> */
    private function changeScopes(User $user, ApplicationIntegration $integration, array $scopes)
    {
        return $this->actingAs($user)->patchJson('/api/users/me/integrations/'.$integration->id.'/scopes', ['scopes' => $scopes]);
    }

    private function scopesWithWrite(): array
    {
        return [
            IntegrationScopeType::PROFILE_SELF_READ,
            IntegrationScopeType::ATTENDANCE_SELF_READ,
            IntegrationScopeType::ATTENDANCE_SELF_CLOCK,
        ];
    }

    public function test_a_link_authorized_through_a_trusted_destination_can_add_write_scopes_later(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->postJson(self::DESTINATIONS_URL, ['redirect_uri' => self::MUSE, 'label' => 'Muse'])->assertCreated();
        $integration = $this->authorizeReadOnly($admin, 'client-dcr-scope', [self::MUSE]);

        $this->changeScopes($admin, $integration, $this->scopesWithWrite())->assertOk();

        $this->assertContains(IntegrationScopeType::ATTENDANCE_SELF_CLOCK, $integration->fresh()->scopes()->pluck('scope')->all());
    }

    public function test_after_the_destination_is_untrusted_adding_write_scopes_is_refused(): void
    {
        $admin = $this->admin();
        $id = $this->actingAs($admin)->postJson(self::DESTINATIONS_URL, ['redirect_uri' => self::MUSE, 'label' => 'Muse'])->assertCreated()->json('data.destination_id');
        $integration = $this->authorizeReadOnly($admin, 'client-dcr-untrust', [self::MUSE]);

        $this->actingAs($admin)->deleteJson(self::DESTINATIONS_URL.'/'.$id)->assertNoContent();

        $this->changeScopes($admin, $integration, $this->scopesWithWrite())->assertStatus(422)->assertJsonValidationErrors('scopes');
        $this->assertNotContains(IntegrationScopeType::ATTENDANCE_SELF_CLOCK, $integration->fresh()->scopes()->pluck('scope')->all());
    }

    public function test_the_allows_write_scopes_flag_follows_the_destination_trust(): void
    {
        $admin = $this->admin();
        $id = $this->actingAs($admin)->postJson(self::DESTINATIONS_URL, ['redirect_uri' => self::MUSE, 'label' => 'Muse'])->assertCreated()->json('data.destination_id');
        $integration = $this->authorizeReadOnly($admin, 'client-dcr-flag', [self::MUSE]);

        // 一覧(配列で返る)の先頭が本テストの連携。allows_write_scopes で判定の結果を見る。
        $this->actingAs($admin)->getJson('/api/users/me/integrations')->assertOk()->assertJsonPath('0.allows_write_scopes', true);

        $this->actingAs($admin)->deleteJson(self::DESTINATIONS_URL.'/'.$id)->assertNoContent();
        $this->actingAs($admin)->getJson('/api/users/me/integrations')->assertOk()->assertJsonPath('0.allows_write_scopes', false);
        $this->assertSame(1, ApplicationIntegration::query()->where('id', $integration->id)->count());
    }

    public function test_a_link_without_a_recorded_redirect_uri_keeps_the_previous_refusal(): void
    {
        $admin = $this->admin();
        // 接続先が認定されていても、接続先の記録が無い旧い連携は接続先では判定しない(従来どおり拒否)。
        $this->actingAs($admin)->postJson(self::DESTINATIONS_URL, ['redirect_uri' => self::MUSE, 'label' => 'Muse'])->assertCreated();
        $integration = $this->authorizeReadOnly($admin, 'client-old-link', null);

        $this->assertSame([], $integration->redirect_uris);
        $this->changeScopes($admin, $integration, $this->scopesWithWrite())->assertStatus(422)->assertJsonValidationErrors('scopes');
    }

    public function test_a_link_with_one_untrusted_uri_among_the_trusted_ones_cannot_add_write_scopes(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->postJson(self::DESTINATIONS_URL, ['redirect_uri' => self::MUSE, 'label' => 'Muse'])->assertCreated();
        $integration = $this->authorizeReadOnly($admin, 'client-partial-scope', [self::MUSE, 'https://other.example.test/cb']);

        $this->changeScopes($admin, $integration, $this->scopesWithWrite())->assertStatus(422);
    }

    public function test_the_destination_key_helper_matches_the_stored_destination(): void
    {
        $admin = $this->admin();
        $id = $this->actingAs($admin)->postJson(self::DESTINATIONS_URL, ['redirect_uri' => self::MUSE, 'label' => 'Muse'])->assertCreated()->json('data.destination_id');

        $this->assertSame(McpDestinationUri::destinationId(self::MUSE), $id);
        $this->bus()->dispatch(new UntrustMcpDestination($id, $admin->id));
    }

    private function bus(): CommandBus
    {
        return app(CommandBus::class);
    }
}
