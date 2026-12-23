<?php

namespace Tests\Feature\Integration;

use App\Domain\Integration\Support\IntegrationRevocationReason;
use App\Models\ApplicationIntegration;
use App\Models\IntegrationClientType;
use App\Models\IntegrationScopeType;
use App\Models\McpLinkCode;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsMcpLinkRequests;
use Tests\TestCase;

/**
 * 連携の停止の呼び出し元が、該当する理由(`reason`)を記録すること(changesets/20261223-integration-revocation-sync 決定6)。
 * 停止の理由は、停止のイベントと`application_integrations.revoked_reason`・`ApplicationIntegrationResource.revoked_reason`に出る。
 */
class RevocationReasonRecordingTest extends TestCase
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
     * @param  array<string, mixed>  $claims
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

    private function exchange(string $code, string $nonce, ?string $replace = null)
    {
        return $this->postJson('/api/integrations/mcp-link/exchange', [
            'code' => $code, 'nonce' => $nonce, 'replace_integration_id' => $replace,
        ], ['X-Mcp-Link-Secret' => self::MCP_SHARED_SECRET]);
    }

    /**
     * 停止のイベントの理由(`reason`)を、連携ごとに返す。
     *
     * @return array<string, string|null>
     */
    private function revokedReasons(): array
    {
        return DB::table('stored_events')->where('event_class', 'application_integration.revoked')->get()
            ->mapWithKeys(fn ($row) => [$row->aggregate_uuid => json_decode($row->event_properties, true)['reason'] ?? null])
            ->all();
    }

    public function test_the_owner_revoking_their_integration_records_user(): void
    {
        $employee = User::factory()->create();
        $created = $this->actingAs($employee)->postJson('/api/users/me/integrations', [
            'client_type' => IntegrationClientType::API_CLIENT,
            'client_name' => 'カスタム連携',
            'scopes' => [IntegrationScopeType::SCHEDULE_SELF_READ],
        ])->assertCreated();
        $integrationId = $created->json('integration.id');

        $response = $this->actingAs($employee)->postJson("/api/users/me/integrations/{$integrationId}/revoke")->assertSuccessful();

        $this->assertSame(IntegrationRevocationReason::USER, $this->revokedReasons()[$integrationId]);
        // 一覧・停止の応答の表示用の理由(ApplicationIntegrationResource.revoked_reason)。
        $this->assertSame('revoked', $response->json('status'));
        $this->assertSame(IntegrationRevocationReason::USER, $response->json('revoked_reason'));
        $this->assertSame(IntegrationRevocationReason::USER, ApplicationIntegration::query()->findOrFail($integrationId)->revoked_reason);
    }

    public function test_an_admin_revoking_another_employees_integration_records_admin(): void
    {
        $owner = User::factory()->create();
        $integrationId = $this->actingAs($owner)->postJson('/api/users/me/integrations', [
            'client_type' => IntegrationClientType::API_CLIENT,
            'client_name' => '他人の連携',
            'scopes' => [IntegrationScopeType::SCHEDULE_SELF_READ],
        ])->assertCreated()->json('integration.id');

        $admin = User::factory()->create();
        $this->assignRole($admin, Role::query()->create(['code' => Role::ADMIN, 'name' => '管理者']));
        Sanctum::actingAs($admin, ['*']);

        $this->postJson("/api/users/me/integrations/{$integrationId}/revoke")->assertSuccessful()
            ->assertJsonPath('revoked_reason', IntegrationRevocationReason::ADMIN);
        $this->assertSame(IntegrationRevocationReason::ADMIN, $this->revokedReasons()[$integrationId]);
    }

    public function test_replacing_an_integration_on_reconnect_records_replaced(): void
    {
        $user = User::factory()->create();
        $old = $this->authorizeAs($user, [IntegrationScopeType::PROFILE_SELF_READ], ['nonce' => $this->mcpNonce('1')]);
        $this->exchange($old['code'], $old['nonce'])->assertOk();
        $new = $this->authorizeAs($user, [IntegrationScopeType::PROFILE_SELF_READ], ['nonce' => $this->mcpNonce('2')]);

        $this->exchange($new['code'], $new['nonce'], $old['integration_id'])->assertOk();

        $this->assertSame(IntegrationRevocationReason::REPLACED, $this->revokedReasons()[$old['integration_id']]);
    }

    public function test_pruning_an_unlinked_integration_records_unlinked(): void
    {
        $user = User::factory()->create();
        $unlinked = $this->authorizeAs($user, [IntegrationScopeType::PROFILE_SELF_READ], ['nonce' => $this->mcpNonce('1')]);

        $this->travel(3)->minutes();
        Artisan::call('integrations:prune-unlinked-mcp');

        $this->assertSame(IntegrationRevocationReason::UNLINKED, $this->revokedReasons()[$unlinked['integration_id']]);
    }

    public function test_revoking_all_mcp_integrations_records_revoke_all(): void
    {
        $user = User::factory()->create();
        $mcp = $this->authorizeAs($user, [IntegrationScopeType::PROFILE_SELF_READ]);
        $this->exchange($mcp['code'], $mcp['nonce'])->assertOk();

        Artisan::call('integrations:revoke-all-mcp');

        $this->assertSame(IntegrationRevocationReason::REVOKE_ALL, $this->revokedReasons()[$mcp['integration_id']]);
    }
}
