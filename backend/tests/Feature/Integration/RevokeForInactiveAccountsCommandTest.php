<?php

namespace Tests\Feature\Integration;

use App\Console\CurrentAdminCommandRun;
use App\Domain\EventSourcing\CommandBus;
use App\Domain\Integration\Commands\RegisterIntegration;
use App\Domain\Integration\Support\IntegrationRevocationReason;
use App\Models\AdminCommandRun;
use App\Models\ApplicationIntegration;
use App\Models\IntegrationClientType;
use App\Models\IntegrationScopeType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 退職・無効化された利用者が残している有効な連携を停止する運用コマンド
 * (changesets/20261223-integration-revocation-sync 決定3)。試し実行が既定・冪等・退職者の連携だけを停止する。
 */
class RevokeForInactiveAccountsCommandTest extends TestCase
{
    use RefreshDatabase;

    private function integrationOf(User $owner, string $name): ApplicationIntegration
    {
        return app(CommandBus::class)->dispatch(new RegisterIntegration(
            ownerUserId: $owner->id,
            clientType: IntegrationClientType::API_CLIENT,
            clientName: $name,
            purpose: null,
            scopes: [IntegrationScopeType::PROFILE_SELF_READ],
            registeredByUserId: $owner->id,
        ))['integration'];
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

    /**
     * 停止の仕組みが入る前に、退職・無効化された利用者の連携が残っている状態を作る(利用者の行だけを直接書き換える)。
     *
     * @return array{retired: ApplicationIntegration, retiredSecond: ApplicationIntegration, pending: ApplicationIntegration, leave: ApplicationIntegration, active: ApplicationIntegration}
     */
    private function legacyData(): array
    {
        $retired = User::factory()->create(['account_status' => 'active']);
        $pending = User::factory()->create(['account_status' => 'active']);
        $leave = User::factory()->create(['account_status' => 'active']);
        $active = User::factory()->create(['account_status' => 'active']);

        $data = [
            'retired' => $this->integrationOf($retired, '退職者A'),
            'retiredSecond' => $this->integrationOf($retired, '退職者B'),
            'pending' => $this->integrationOf($pending, '承認待ち'),
            'leave' => $this->integrationOf($leave, '休職'),
            'active' => $this->integrationOf($active, '在籍'),
        ];

        $retired->update(['account_status' => 'retired']);
        $pending->update(['account_status' => 'pending']);
        $leave->update(['account_status' => 'leave']);

        return $data;
    }

    public function test_a_dry_run_reports_the_targets_and_changes_nothing(): void
    {
        $data = $this->legacyData();

        Artisan::call('integrations:revoke-for-inactive-accounts');

        $this->assertStringContainsString('3 件が対象です', Artisan::output());
        $this->assertSame(['active', null], $this->statusOf($data['retired']));
        $this->assertSame(['active', null], $this->statusOf($data['pending']));
        $this->assertSame(0, $this->revokedEventCount());
    }

    public function test_execution_revokes_only_the_integrations_of_unusable_accounts(): void
    {
        $data = $this->legacyData();

        Artisan::call('integrations:revoke-for-inactive-accounts', ['--execute' => true]);

        $this->assertSame(['revoked', IntegrationRevocationReason::ACCOUNT_INACTIVE], $this->statusOf($data['retired']));
        $this->assertSame(['revoked', IntegrationRevocationReason::ACCOUNT_INACTIVE], $this->statusOf($data['retiredSecond']));
        $this->assertSame(['revoked', IntegrationRevocationReason::ACCOUNT_INACTIVE], $this->statusOf($data['pending']));
        $this->assertSame(['active', null], $this->statusOf($data['leave']));
        $this->assertSame(['active', null], $this->statusOf($data['active']));
        $this->assertSame(3, $this->revokedEventCount());
        // 管理画面からの実行ではないため、持ち主を操作者として記録する。
        $this->assertSame(
            $data['retired']->owner_user_id,
            json_decode(DB::table('stored_events')->where('aggregate_uuid', $data['retired']->id)->where('event_class', 'application_integration.revoked')->value('event_properties'), true)['revokedByUserId'],
        );
    }

    public function test_running_again_changes_nothing(): void
    {
        $this->legacyData();
        Artisan::call('integrations:revoke-for-inactive-accounts', ['--execute' => true]);
        $eventsAfterFirstRun = $this->revokedEventCount();

        Artisan::call('integrations:revoke-for-inactive-accounts', ['--execute' => true]);

        $this->assertStringContainsString('0 件の連携を停止しました', Artisan::output());
        $this->assertSame($eventsAfterFirstRun, $this->revokedEventCount());
    }

    public function test_the_admin_who_runs_it_is_recorded_as_the_operator(): void
    {
        $data = $this->legacyData();
        $admin = User::factory()->create();
        $run = (new AdminCommandRun)->forceFill(['requested_by_user_id' => $admin->id]);
        app()->instance(CurrentAdminCommandRun::class, new CurrentAdminCommandRun($run));

        Artisan::call('integrations:revoke-for-inactive-accounts', ['--execute' => true]);

        $this->assertSame(
            $admin->id,
            json_decode(DB::table('stored_events')->where('aggregate_uuid', $data['retired']->id)->where('event_class', 'application_integration.revoked')->value('event_properties'), true)['revokedByUserId'],
        );
    }
}
