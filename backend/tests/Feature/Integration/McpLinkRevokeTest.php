<?php

namespace Tests\Feature\Integration;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\Integration\Commands\RegisterIntegration;
use App\Domain\Integration\Support\IntegrationRevocationReason;
use App\Models\ApplicationIntegration;
use App\Models\IntegrationClientType;
use App\Models\IntegrationScopeType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\Concerns\BuildsMcpLinkRequests;
use Tests\TestCase;

/**
 * mcpからの失効の通知(`POST /integrations/mcp-link/revoke`)(changesets/20261223-integration-revocation-sync 決定4・5)。
 * 該当する連携だけを停止し、該当しない通知は204で何も変えない。共有シークレットで認証し、メールはイベントに残さない。
 */
class McpLinkRevokeTest extends TestCase
{
    use BuildsMcpLinkRequests;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureMcpLink();
    }

    private function mcpIntegration(User $owner, string $name = 'Claude'): ApplicationIntegration
    {
        return app(CommandBus::class)->dispatch(new RegisterIntegration(
            ownerUserId: $owner->id,
            clientType: IntegrationClientType::MCP_CLIENT,
            clientName: $name,
            purpose: null,
            scopes: [IntegrationScopeType::PROFILE_SELF_READ],
            registeredByUserId: $owner->id,
            operationRoute: 'mcp',
            clientId: 'client-'.$name,
            isClientVerified: true,
            claimScopes: [IntegrationScopeType::PROFILE_SELF_READ],
        ))['integration'];
    }

    private function apiIntegration(User $owner): ApplicationIntegration
    {
        return app(CommandBus::class)->dispatch(new RegisterIntegration(
            ownerUserId: $owner->id,
            clientType: IntegrationClientType::API_CLIENT,
            clientName: '個別',
            purpose: null,
            scopes: [IntegrationScopeType::PROFILE_SELF_READ],
            registeredByUserId: $owner->id,
        ))['integration'];
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function notify(array $body, ?string $secret = self::MCP_SHARED_SECRET)
    {
        $headers = $secret === null ? [] : ['X-Mcp-Link-Secret' => $secret];

        return $this->postJson('/api/integrations/mcp-link/revoke', $body, $headers);
    }

    private function statusOf(ApplicationIntegration $integration): array
    {
        $row = ApplicationIntegration::query()->findOrFail($integration->id);

        return [$row->status, $row->revoked_reason];
    }

    private function revokedEventCount(): int
    {
        return DB::table('stored_events')->where('event_class', 'application_integration.revoked')->count();
    }

    public function test_a_notice_with_the_shared_secret_revokes_the_mcp_integration_with_the_mapped_reason(): void
    {
        $owner = User::factory()->create(['email' => 'owner@example.com']);
        $mcp = $this->mcpIntegration($owner);

        $this->notify(['integration_id' => $mcp->id, 'reason' => 'token_revoked', 'owner_email' => 'owner@example.com'])
            ->assertNoContent();

        $this->assertSame(['revoked', IntegrationRevocationReason::MCP_TOKEN_REVOKED], $this->statusOf($mcp));
        $this->assertSame(1, $this->revokedEventCount());
        // 連携の認証キー(Sanctumのトークン)も削除される。
        $this->assertFalse(PersonalAccessToken::query()->whereKey($mcp->personal_access_token_id)->exists());
    }

    public function test_the_owner_email_is_matched_case_insensitively_and_is_not_stored_in_events(): void
    {
        $owner = User::factory()->create(['email' => 'Owner@Example.com']);
        $mcp = $this->mcpIntegration($owner);

        $this->notify(['integration_id' => $mcp->id, 'reason' => 'token_revoked', 'owner_email' => 'owner@EXAMPLE.com'])
            ->assertNoContent();

        $this->assertSame('revoked', ApplicationIntegration::query()->findOrFail($mcp->id)->status);
        $events = DB::table('stored_events')->where('event_class', 'application_integration.revoked')->get()->toJson();
        $this->assertStringNotContainsString('example.com', $events);
    }

    public function test_a_wrong_or_missing_secret_is_rejected_and_changes_nothing(): void
    {
        $owner = User::factory()->create(['email' => 'owner@example.com']);
        $mcp = $this->mcpIntegration($owner);
        $body = ['integration_id' => $mcp->id, 'reason' => 'token_revoked', 'owner_email' => 'owner@example.com'];

        $this->notify($body, 'wrong-secret')->assertUnauthorized();
        $this->notify($body, null)->assertUnauthorized();

        $this->assertSame(['active', null], $this->statusOf($mcp));
        $this->assertSame(0, $this->revokedEventCount());
    }

    public function test_notices_that_do_not_match_a_stoppable_integration_are_accepted_and_change_nothing(): void
    {
        $owner = User::factory()->create(['email' => 'owner@example.com']);
        $mcp = $this->mcpIntegration($owner);
        $api = $this->apiIntegration($owner);
        $other = User::factory()->create(['email' => 'other@example.com']);
        $this->mcpIntegration($other, 'Other');

        $this->notify(['integration_id' => 'missing', 'reason' => 'token_revoked', 'owner_email' => 'owner@example.com'])->assertNoContent();
        $this->notify(['integration_id' => $mcp->id, 'reason' => 'token_revoked', 'owner_email' => 'other@example.com'])->assertNoContent();
        $this->notify(['integration_id' => $mcp->id, 'reason' => 'token_revoked', 'owner_email' => 'typo@example.com'])->assertNoContent();
        $this->notify(['integration_id' => $api->id, 'reason' => 'token_revoked', 'owner_email' => 'owner@example.com'])->assertNoContent();

        $this->assertSame(['active', null], $this->statusOf($mcp));
        $this->assertSame(['active', null], $this->statusOf($api));
        $this->assertSame(0, $this->revokedEventCount());
    }

    public function test_an_already_revoked_integration_is_not_recorded_again(): void
    {
        $owner = User::factory()->create(['email' => 'owner@example.com']);
        $mcp = $this->mcpIntegration($owner);
        $body = ['integration_id' => $mcp->id, 'reason' => 'token_revoked', 'owner_email' => 'owner@example.com'];

        $this->notify($body)->assertNoContent();
        $this->notify($body)->assertNoContent();

        $this->assertSame(1, $this->revokedEventCount());
        $this->assertSame(['revoked', IntegrationRevocationReason::MCP_TOKEN_REVOKED], $this->statusOf($mcp));
    }

    public function test_replaced_revokes_the_old_integration_when_the_new_one_is_the_same_owners_mcp_integration(): void
    {
        $owner = User::factory()->create(['email' => 'owner@example.com']);
        $old = $this->mcpIntegration($owner, 'Old');
        $new = $this->mcpIntegration($owner, 'New');

        $this->notify(['integration_id' => $old->id, 'reason' => 'replaced', 'owner_email' => 'owner@example.com', 'replaced_by' => $new->id])
            ->assertNoContent();

        $this->assertSame(['revoked', IntegrationRevocationReason::REPLACED], $this->statusOf($old));
        $this->assertSame(['active', null], $this->statusOf($new));
    }

    public function test_replaced_is_ignored_when_the_replacement_belongs_to_another_owner_or_is_not_mcp(): void
    {
        $owner = User::factory()->create(['email' => 'owner@example.com']);
        $other = User::factory()->create(['email' => 'other@example.com']);
        $old = $this->mcpIntegration($owner, 'Old');
        $foreignNew = $this->mcpIntegration($other, 'Foreign');
        $apiNew = $this->apiIntegration($owner);

        $this->notify(['integration_id' => $old->id, 'reason' => 'replaced', 'owner_email' => 'owner@example.com', 'replaced_by' => $foreignNew->id])
            ->assertNoContent();
        $this->notify(['integration_id' => $old->id, 'reason' => 'replaced', 'owner_email' => 'owner@example.com', 'replaced_by' => $apiNew->id])
            ->assertNoContent();
        $this->notify(['integration_id' => $old->id, 'reason' => 'replaced', 'owner_email' => 'owner@example.com', 'replaced_by' => 'missing'])
            ->assertNoContent();

        $this->assertSame(['active', null], $this->statusOf($old));
        $this->assertSame(0, $this->revokedEventCount());
    }

    public function test_replaced_requires_replaced_by_and_unknown_reasons_are_rejected(): void
    {
        $owner = User::factory()->create(['email' => 'owner@example.com']);
        $mcp = $this->mcpIntegration($owner);

        $this->notify(['integration_id' => $mcp->id, 'reason' => 'replaced', 'owner_email' => 'owner@example.com'])
            ->assertUnprocessable()->assertJsonValidationErrors(['replaced_by']);
        $this->notify(['integration_id' => $mcp->id, 'reason' => 'free text', 'owner_email' => 'owner@example.com'])
            ->assertUnprocessable()->assertJsonValidationErrors(['reason']);
        $this->notify(['integration_id' => $mcp->id, 'owner_email' => 'owner@example.com'])
            ->assertUnprocessable()->assertJsonValidationErrors(['reason']);
        $this->notify(['reason' => 'token_revoked', 'owner_email' => 'owner@example.com'])
            ->assertUnprocessable()->assertJsonValidationErrors(['integration_id']);

        $this->assertSame(['active', null], $this->statusOf($mcp));
    }

    public function test_the_mcp_revoke_limiter_allows_600_per_minute_and_is_a_separate_bucket_from_exchange(): void
    {
        $limit = RateLimiter::limiter('mcp-link-revoke')(Request::create('/api/integrations/mcp-link/revoke', 'POST'));
        $this->assertSame(600, $limit->maxAttempts);

        // 交換(60回/分)を使い切っても、失効の通知は別のバケットで受理される。
        $owner = User::factory()->create(['email' => 'owner@example.com']);
        $mcp = $this->mcpIntegration($owner);
        for ($i = 0; $i < 60; $i++) {
            $this->postJson('/api/integrations/mcp-link/exchange', [], ['X-Mcp-Link-Secret' => 'wrong']);
        }
        $this->postJson('/api/integrations/mcp-link/exchange', [], ['X-Mcp-Link-Secret' => 'wrong'])->assertStatus(429);

        $this->notify(['integration_id' => $mcp->id, 'reason' => 'token_revoked', 'owner_email' => 'owner@example.com'])
            ->assertNoContent();
        $this->assertSame('revoked', ApplicationIntegration::query()->findOrFail($mcp->id)->status);
    }
}
