<?php

namespace Tests\Feature\Integration;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\EventSourcing\Rebuild\ReadModelRebuilder;
use App\Domain\Integration\Commands\DisableIntegration;
use App\Domain\Integration\Commands\EnableIntegration;
use App\Domain\Integration\Commands\RegisterIntegration;
use App\Domain\Integration\Commands\RevokeIntegration;
use App\Domain\Integration\Support\IntegrationRevocationReason;
use App\Models\IntegrationClientType;
use App\Models\IntegrationScopeType;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\Feature\EventSourcing\Concerns\BuildsReadModelRebuildFixtures;
use Tests\TestCase;

/**
 * 無効化・有効化の状態は、イベントから作り直せる(changeset 20261224 §5「リビルドで同じ結果」)。
 * 無効化・有効化は`revoked_reason`を変えない。
 */
class IntegrationDisableEnableRebuildTest extends TestCase
{
    use BuildsReadModelRebuildFixtures;
    use DatabaseMigrations;

    public function runDatabaseMigrations()
    {
        $this->runRebuildDatabaseMigrations();
    }

    protected function setUp(): void
    {
        parent::setUp();
        ReadModelRebuilder::clearHeartbeat();
        config(['read_model_rebuild.claim_wait_seconds' => 0]);
        $this->seedAccessControl();
    }

    protected function tearDown(): void
    {
        ReadModelRebuilder::clearHeartbeat();
        parent::tearDown();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function integrationRows(): array
    {
        return DB::table('application_integrations')->orderBy('id')
            ->get(['id', 'status', 'revoked_reason', 'owner_user_id', 'client_type'])
            ->map(fn ($row) => (array) $row)->all();
    }

    public function test_rebuilding_regenerates_disabled_and_enabled_states_with_null_revoked_reason(): void
    {
        $owner = $this->createEventUser('無効 太郎');
        $bus = app(CommandBus::class);
        $register = fn (string $name) => $bus->dispatch(new RegisterIntegration(
            ownerUserId: $owner->id, clientType: IntegrationClientType::API_CLIENT, clientName: $name, purpose: null,
            scopes: [IntegrationScopeType::PROFILE_SELF_READ], registeredByUserId: $owner->id,
        ))['integration'];

        $disabled = $register('無効化中');
        $reEnabled = $register('無効→有効');
        $deleted = $register('削除済み');
        $bus->dispatch(new DisableIntegration(integrationId: $disabled->id, disabledByUserId: $owner->id));
        $bus->dispatch(new DisableIntegration(integrationId: $reEnabled->id, disabledByUserId: $owner->id));
        $bus->dispatch(new EnableIntegration(integrationId: $reEnabled->id, enabledByUserId: $owner->id));
        $bus->dispatch(new DisableIntegration(integrationId: $deleted->id, disabledByUserId: $owner->id));
        $bus->dispatch(new RevokeIntegration(integrationId: $deleted->id, revokedByUserId: $owner->id, reason: IntegrationRevocationReason::USER));

        $before = $this->integrationRows();

        // 行を壊してから、イベントから作り直す。
        DB::table('application_integrations')->delete();
        (new ReadModelRebuilder)->rebuild(false);
        $once = $this->integrationRows();

        $this->assertEqualsCanonicalizing($before, $once);
        $statuses = collect($once)->pluck('status', 'id')->all();
        $this->assertSame('disabled', $statuses[$disabled->id]);
        $this->assertSame('active', $statuses[$reEnabled->id]);
        $this->assertSame('revoked', $statuses[$deleted->id]);
        $reasons = collect($once)->pluck('revoked_reason', 'id')->all();
        $this->assertNull($reasons[$disabled->id]);
        $this->assertNull($reasons[$reEnabled->id]);
        $this->assertSame(IntegrationRevocationReason::USER, $reasons[$deleted->id]);

        // 何度作り直しても同じ結果になる。
        (new ReadModelRebuilder)->rebuild(false);
        $this->assertSame($once, $this->integrationRows());
    }
}
