<?php

namespace Tests\Feature\Integration;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\Integration\Commands\RegisterIntegration;
use App\Domain\Integration\Commands\RevokeIntegration;
use App\Domain\Integration\Support\IntegrationRevocationReason;
use App\Domain\UserManagement\Aggregates\ExternalHrImportAggregate;
use App\Domain\UserManagement\Aggregates\UserAggregate;
use App\Models\ApplicationIntegration;
use App\Models\IntegrationClientType;
use App\Models\IntegrationScopeType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * 利用者の退職・無効化で、その利用者の有効な連携を全て停止する同期Reactor
 * (changesets/20261223-integration-revocation-sync 決定1・1'・1'')。利用者のイベント(`user.profile_updated`・
 * `external_hr.import_applied`)から始まり、同じトランザクションで`application_integration.revoked`が記録される。
 */
class RevokeIntegrationsOnAccountDeactivatedTest extends TestCase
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

    /**
     * 利用者の状態を、利用者のイベントで変える(`UserProfileUpdated`)。
     */
    private function updateAccountStatus(User $user, string $from, string $to, ?string $changedBy = null): void
    {
        UserAggregate::retrieve($user->id)
            ->updateProfile(['account_status' => $from], ['account_status' => $to], $changedBy ?? $user->id)
            ->persist();
    }

    private function statusOf(ApplicationIntegration $integration): array
    {
        $row = ApplicationIntegration::query()->findOrFail($integration->id);

        return [$row->status, $row->revoked_reason];
    }

    private function revokedEventsFor(ApplicationIntegration $integration): int
    {
        return DB::table('stored_events')
            ->where('event_class', 'application_integration.revoked')
            ->where('aggregate_uuid', $integration->id)
            ->count();
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function deactivatedStatuses(): array
    {
        return [
            'pending（承認待ち）' => ['pending'],
            'suspended（停止中）' => ['suspended'],
            'retired（退職）' => ['retired'],
            'disabled（無効）' => ['disabled'],
        ];
    }

    #[DataProvider('deactivatedStatuses')]
    public function test_a_profile_update_to_an_unusable_status_revokes_all_active_integrations_of_that_user(string $status): void
    {
        $owner = User::factory()->create(['account_status' => 'active']);
        $api = $this->register($owner, IntegrationClientType::API_CLIENT, 'API');
        $mcp = $this->register($owner, IntegrationClientType::MCP_CLIENT, 'Claude');

        $this->updateAccountStatus($owner, 'active', $status);

        $this->assertSame(['revoked', IntegrationRevocationReason::ACCOUNT_INACTIVE], $this->statusOf($api));
        $this->assertSame(['revoked', IntegrationRevocationReason::ACCOUNT_INACTIVE], $this->statusOf($mcp));
        $this->assertSame(1, $this->revokedEventsFor($api));
        $this->assertSame(1, $this->revokedEventsFor($mcp));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function usableStatuses(): array
    {
        return [
            'active（在籍）' => ['active'],
            'leave（休職）' => ['leave'],
        ];
    }

    #[DataProvider('usableStatuses')]
    public function test_a_profile_update_to_an_active_or_leave_status_keeps_the_integrations(string $status): void
    {
        $owner = User::factory()->create(['account_status' => 'pending']);
        $api = $this->register($owner, IntegrationClientType::API_CLIENT, 'API');

        $this->updateAccountStatus($owner, 'pending', $status);

        $this->assertSame(['active', null], $this->statusOf($api));
        $this->assertSame(0, $this->revokedEventsFor($api));
    }

    public function test_a_profile_update_without_the_account_status_changes_nothing(): void
    {
        $owner = User::factory()->create(['account_status' => 'active']);
        $api = $this->register($owner, IntegrationClientType::API_CLIENT, 'API');

        UserAggregate::retrieve($owner->id)
            ->updateProfile(['name' => '旧'], ['name' => '新'], $owner->id)
            ->persist();

        $this->assertSame(['active', null], $this->statusOf($api));
        $this->assertSame(0, DB::table('stored_events')->where('event_class', 'application_integration.revoked')->count());
    }

    public function test_other_users_integrations_are_not_changed(): void
    {
        $leaver = User::factory()->create(['account_status' => 'active']);
        $other = User::factory()->create(['account_status' => 'active']);
        $leaverApi = $this->register($leaver, IntegrationClientType::API_CLIENT, 'API');
        $otherApi = $this->register($other, IntegrationClientType::API_CLIENT, 'API');

        $this->updateAccountStatus($leaver, 'active', 'retired');

        $this->assertSame(['revoked', IntegrationRevocationReason::ACCOUNT_INACTIVE], $this->statusOf($leaverApi));
        $this->assertSame(['active', null], $this->statusOf($otherApi));
    }

    public function test_an_already_revoked_integration_is_not_recorded_twice(): void
    {
        $owner = User::factory()->create(['account_status' => 'active']);
        $api = $this->register($owner, IntegrationClientType::API_CLIENT, 'API');
        app(CommandBus::class)->dispatch(new RevokeIntegration(
            integrationId: $api->id, revokedByUserId: $owner->id, reason: IntegrationRevocationReason::USER,
        ));

        $this->updateAccountStatus($owner, 'active', 'retired');

        // 本人が先に停止した理由は残る(退職で上書きしない)。
        $this->assertSame(['revoked', IntegrationRevocationReason::USER], $this->statusOf($api));
        $this->assertSame(1, $this->revokedEventsFor($api));
    }

    public function test_the_revocations_are_recorded_after_the_user_event_in_the_same_store(): void
    {
        $owner = User::factory()->create(['account_status' => 'active']);
        $api = $this->register($owner, IntegrationClientType::API_CLIENT, 'API');

        $this->updateAccountStatus($owner, 'active', 'retired', changedBy: 'admin-user-id');

        $userEventId = DB::table('stored_events')->where('event_class', 'user.profile_updated')->where('aggregate_uuid', $owner->id)->value('id');
        $revoked = DB::table('stored_events')->where('event_class', 'application_integration.revoked')->where('aggregate_uuid', $api->id)->first();
        $this->assertNotNull($revoked);
        $this->assertGreaterThan($userEventId, $revoked->id);
        $this->assertSame('admin-user-id', json_decode($revoked->event_properties, true)['revokedByUserId']);
    }

    public function test_an_external_hr_import_that_retires_a_user_revokes_its_integrations(): void
    {
        $leaver = User::factory()->create(['account_status' => 'active']);
        $stayer = User::factory()->create(['account_status' => 'active']);
        $leaverApi = $this->register($leaver, IntegrationClientType::API_CLIENT, 'API');
        $stayerApi = $this->register($stayer, IntegrationClientType::API_CLIENT, 'API');

        ExternalHrImportAggregate::retrieve((string) Str::uuid())->applyImport([
            ['user_id' => $leaver->id, 'external_subject_id' => 'subject-1', 'changes' => ['account_status' => 'retired'], 'group_code' => null, 'effective_at' => now()->toISOString(), 'is_new' => false],
            ['user_id' => $stayer->id, 'external_subject_id' => 'subject-2', 'changes' => ['department' => '営業'], 'group_code' => null, 'effective_at' => now()->toISOString(), 'is_new' => false],
        ], 'import-actor')->persist();

        $this->assertSame(['revoked', IntegrationRevocationReason::ACCOUNT_INACTIVE], $this->statusOf($leaverApi));
        $this->assertSame(['active', null], $this->statusOf($stayerApi));
    }

    public function test_an_external_hr_import_that_sets_a_usable_status_keeps_the_integrations(): void
    {
        $owner = User::factory()->create(['account_status' => 'pending']);
        $api = $this->register($owner, IntegrationClientType::API_CLIENT, 'API');

        ExternalHrImportAggregate::retrieve((string) Str::uuid())->applyImport([
            ['user_id' => $owner->id, 'external_subject_id' => 'subject-1', 'changes' => ['account_status' => 'leave'], 'group_code' => null, 'effective_at' => now()->toISOString(), 'is_new' => false],
        ], 'import-actor')->persist();

        $this->assertSame(['active', null], $this->statusOf($api));
    }

    public function test_after_retirement_the_existing_integration_token_gets_401_on_access_me(): void
    {
        $owner = User::factory()->create(['account_status' => 'active']);
        $registered = app(CommandBus::class)->dispatch(new RegisterIntegration(
            ownerUserId: $owner->id,
            clientType: IntegrationClientType::MCP_CLIENT,
            clientName: 'Claude',
            purpose: null,
            scopes: [IntegrationScopeType::PROFILE_SELF_READ],
            registeredByUserId: $owner->id,
            operationRoute: 'mcp',
            clientId: 'client-'.Str::random(6),
            isClientVerified: true,
            claimScopes: [IntegrationScopeType::PROFILE_SELF_READ],
        ));
        $token = $registered['plainTextToken'];

        $this->withToken($token)->getJson('/api/access/me')->assertOk();

        $this->updateAccountStatus($owner, 'active', 'retired');

        // 退職で連携が失効し、トークンが削除されるため、Sanctumの認証で401になる(403のaccount_inactiveではない)。
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/access/me')->assertUnauthorized();
        $this->assertSame(['revoked', IntegrationRevocationReason::ACCOUNT_INACTIVE], $this->statusOf($registered['integration']));
    }
}
