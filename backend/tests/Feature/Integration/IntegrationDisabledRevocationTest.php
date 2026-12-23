<?php

namespace Tests\Feature\Integration;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\Integration\Commands\DisableIntegration;
use App\Domain\Integration\Commands\RegisterIntegration;
use App\Domain\Integration\Commands\RevokeIntegrationOnMcpNotice;
use App\Domain\Integration\Support\IntegrationRevocationReason;
use App\Domain\UserManagement\Aggregates\UserAggregate;
use App\Models\ApplicationIntegration;
use App\Models\IntegrationClientType;
use App\Models\IntegrationScopeType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * 無効化中の連携も、一括失効(退職の同期Reactor・運用コマンド・MCP連携の全体停止・mcpの失効通知)の対象になる
 * (changeset 20261224-integration-disable-enable-delete 決定10・6)。削除済みの連携は対象外(何もしない)。
 */
class IntegrationDisabledRevocationTest extends TestCase
{
    use RefreshDatabase;

    private function register(User $owner, string $clientType, string $name): ApplicationIntegration
    {
        $isMcp = $clientType === IntegrationClientType::MCP_CLIENT;

        return app(CommandBus::class)->dispatch(new RegisterIntegration(
            ownerUserId: $owner->id,
            clientType: $clientType,
            clientName: $name,
            purpose: null,
            scopes: [IntegrationScopeType::PROFILE_SELF_READ],
            registeredByUserId: $owner->id,
            operationRoute: $isMcp ? 'mcp' : null,
            clientId: $isMcp ? 'client-'.Str::random(6) : null,
            isClientVerified: $isMcp ? true : null,
            claimScopes: $isMcp ? [IntegrationScopeType::PROFILE_SELF_READ] : null,
        ))['integration'];
    }

    private function disable(ApplicationIntegration $integration, User $by): void
    {
        app(CommandBus::class)->dispatch(new DisableIntegration(integrationId: $integration->id, disabledByUserId: $by->id));
    }

    /**
     * @return array{status: string, revoked_reason: ?string}
     */
    private function rowOf(ApplicationIntegration $integration): array
    {
        $row = ApplicationIntegration::query()->findOrFail($integration->id);

        return ['status' => $row->status, 'revoked_reason' => $row->revoked_reason];
    }

    public function test_retiring_a_user_revokes_the_disabled_integrations_as_well(): void
    {
        $owner = User::factory()->create(['account_status' => 'active']);
        $active = $this->register($owner, IntegrationClientType::API_CLIENT, '有効');
        $disabled = $this->register($owner, IntegrationClientType::MCP_CLIENT, '無効化中');
        $this->disable($disabled, $owner);

        UserAggregate::retrieve($owner->id)
            ->updateProfile(['account_status' => 'active'], ['account_status' => 'retired'], $owner->id)
            ->persist();

        $this->assertSame(['status' => 'revoked', 'revoked_reason' => IntegrationRevocationReason::ACCOUNT_INACTIVE], $this->rowOf($active));
        $this->assertSame(['status' => 'revoked', 'revoked_reason' => IntegrationRevocationReason::ACCOUNT_INACTIVE], $this->rowOf($disabled));
    }

    public function test_the_retirement_reactor_does_not_touch_an_already_deleted_integration(): void
    {
        $owner = User::factory()->create(['account_status' => 'active']);
        $deleted = $this->register($owner, IntegrationClientType::API_CLIENT, '削除済み');
        app(CommandBus::class)->dispatch(new \App\Domain\Integration\Commands\RevokeIntegration(
            integrationId: $deleted->id,
            revokedByUserId: $owner->id,
            reason: IntegrationRevocationReason::USER,
        ));

        UserAggregate::retrieve($owner->id)
            ->updateProfile(['account_status' => 'active'], ['account_status' => 'retired'], $owner->id)
            ->persist();

        // 既に削除済みの連携は、理由を上書きせず、イベントも増やさない(冪等)。
        $this->assertSame(['status' => 'revoked', 'revoked_reason' => IntegrationRevocationReason::USER], $this->rowOf($deleted));
        $this->assertSame(1, \Illuminate\Support\Facades\DB::table('stored_events')
            ->where('event_class', 'application_integration.revoked')
            ->where('aggregate_uuid', $deleted->id)
            ->count());
    }

    public function test_the_inactive_account_command_revokes_disabled_integrations_of_retired_users(): void
    {
        $retired = User::factory()->create(['account_status' => 'active']);
        $disabled = $this->register($retired, IntegrationClientType::API_CLIENT, '退職者の無効化中');
        $this->disable($disabled, $retired);
        $retired->update(['account_status' => 'retired']);

        Artisan::call('integrations:revoke-for-inactive-accounts');
        $this->assertSame('disabled', $this->rowOf($disabled)['status'], '試し実行では変えない');

        Artisan::call('integrations:revoke-for-inactive-accounts', ['--execute' => true]);
        $this->assertSame(['status' => 'revoked', 'revoked_reason' => IntegrationRevocationReason::ACCOUNT_INACTIVE], $this->rowOf($disabled));
    }

    public function test_revoke_all_mcp_revokes_active_and_disabled_mcp_clients_but_not_api_clients(): void
    {
        $owner = User::factory()->create(['account_status' => 'active']);
        $activeMcp = $this->register($owner, IntegrationClientType::MCP_CLIENT, 'MCP有効');
        $disabledMcp = $this->register($owner, IntegrationClientType::MCP_CLIENT, 'MCP無効化中');
        $this->disable($disabledMcp, $owner);
        $disabledApi = $this->register($owner, IntegrationClientType::API_CLIENT, 'API無効化中');
        $this->disable($disabledApi, $owner);

        Artisan::call('integrations:revoke-all-mcp');

        $this->assertSame(['status' => 'revoked', 'revoked_reason' => IntegrationRevocationReason::REVOKE_ALL], $this->rowOf($activeMcp));
        $this->assertSame(['status' => 'revoked', 'revoked_reason' => IntegrationRevocationReason::REVOKE_ALL], $this->rowOf($disabledMcp));
        // 手動のAPI連携は対象外(無効化のまま残る)。
        $this->assertSame('disabled', $this->rowOf($disabledApi)['status']);
    }

    public function test_an_mcp_token_revoked_notice_revokes_a_disabled_integration(): void
    {
        $owner = User::factory()->create(['account_status' => 'active']);
        $disabled = $this->register($owner, IntegrationClientType::MCP_CLIENT, 'MCP無効化中');
        $this->disable($disabled, $owner);

        app(CommandBus::class)->dispatch(new RevokeIntegrationOnMcpNotice(
            integrationId: $disabled->id,
            reason: 'token_revoked',
            ownerEmail: (string) $owner->email,
        ));

        $this->assertSame(['status' => 'revoked', 'revoked_reason' => IntegrationRevocationReason::MCP_TOKEN_REVOKED], $this->rowOf($disabled));
    }

    public function test_a_replaced_notice_revokes_the_disabled_old_integration(): void
    {
        $owner = User::factory()->create(['account_status' => 'active']);
        $old = $this->register($owner, IntegrationClientType::MCP_CLIENT, '旧MCP');
        $this->disable($old, $owner);
        $new = $this->register($owner, IntegrationClientType::MCP_CLIENT, '新MCP');

        app(CommandBus::class)->dispatch(new RevokeIntegrationOnMcpNotice(
            integrationId: $old->id,
            reason: 'replaced',
            ownerEmail: (string) $owner->email,
            replacedBy: $new->id,
        ));

        $this->assertSame(['status' => 'revoked', 'revoked_reason' => IntegrationRevocationReason::REPLACED], $this->rowOf($old));
        $this->assertSame('active', $this->rowOf($new)['status']);
    }

    public function test_a_notice_does_nothing_to_an_already_deleted_integration(): void
    {
        $owner = User::factory()->create(['account_status' => 'active']);
        $mcp = $this->register($owner, IntegrationClientType::MCP_CLIENT, '削除済みMCP');
        app(CommandBus::class)->dispatch(new \App\Domain\Integration\Commands\RevokeIntegration(
            integrationId: $mcp->id,
            revokedByUserId: $owner->id,
            reason: IntegrationRevocationReason::USER,
        ));

        app(CommandBus::class)->dispatch(new RevokeIntegrationOnMcpNotice(
            integrationId: $mcp->id,
            reason: 'token_revoked',
            ownerEmail: (string) $owner->email,
        ));

        $this->assertSame(['status' => 'revoked', 'revoked_reason' => IntegrationRevocationReason::USER], $this->rowOf($mcp));
    }
}
