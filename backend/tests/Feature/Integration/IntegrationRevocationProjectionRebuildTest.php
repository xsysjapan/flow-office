<?php

namespace Tests\Feature\Integration;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\EventSourcing\Rebuild\ReadModelRebuilder;
use App\Domain\Integration\Commands\RegisterIntegration;
use App\Domain\Integration\Commands\RevokeIntegration;
use App\Domain\Integration\Support\IntegrationRevocationReason;
use App\Models\IntegrationClientType;
use App\Models\IntegrationScopeType;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsMcpLinkRequests;
use Tests\Feature\EventSourcing\Concerns\BuildsReadModelRebuildFixtures;
use Tests\TestCase;

/**
 * 連携の停止の理由(`revoked_reason`)は、イベントから作り直せる(changesets/20261223-integration-revocation-sync 決定7')。
 * 理由の項目が無かった時代の停止イベントは、作り直しても`revoked_reason`がnullのまま(旧イベントを読める)。
 */
class IntegrationRevocationProjectionRebuildTest extends TestCase
{
    use BuildsMcpLinkRequests;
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

    public function test_rebuilding_regenerates_the_revoked_reason_and_keeps_old_events_null(): void
    {
        $owner = $this->createEventUser('停止 太郎');
        $bus = app(CommandBus::class);
        $register = fn (string $name) => $bus->dispatch(new RegisterIntegration(
            ownerUserId: $owner->id, clientType: IntegrationClientType::API_CLIENT, clientName: $name, purpose: null,
            scopes: [IntegrationScopeType::PROFILE_SELF_READ], registeredByUserId: $owner->id,
        ))['integration'];

        $byUser = $register('本人');
        $byReplace = $register('置換');
        $legacy = $register('旧');
        $bus->dispatch(new RevokeIntegration(integrationId: $byUser->id, revokedByUserId: $owner->id, reason: IntegrationRevocationReason::USER));
        $bus->dispatch(new RevokeIntegration(integrationId: $byReplace->id, revokedByUserId: $owner->id, reason: IntegrationRevocationReason::REPLACED));
        $bus->dispatch(new RevokeIntegration(integrationId: $legacy->id, revokedByUserId: $owner->id, reason: IntegrationRevocationReason::UNLINKED));

        // 旧イベント(理由の項目が無かった時代)に書き換える。
        $row = DB::table('stored_events')->where('event_class', 'application_integration.revoked')->where('aggregate_uuid', $legacy->id)->firstOrFail();
        $payload = json_decode($row->event_properties, true);
        unset($payload['reason']);
        DB::table('stored_events')->where('id', $row->id)->update(['event_properties' => json_encode($payload)]);

        // 行を壊してから、イベントから作り直す。
        DB::table('application_integrations')->delete();
        (new ReadModelRebuilder)->rebuild(false);
        $once = $this->integrationRows();

        $reasons = collect($once)->pluck('revoked_reason', 'id')->all();
        // 行の並びは主キー順(UUID)なので、キーで比べる。
        $this->assertEqualsCanonicalizing([
            $byUser->id => IntegrationRevocationReason::USER,
            $byReplace->id => IntegrationRevocationReason::REPLACED,
            $legacy->id => null,
        ], $reasons);
        $this->assertSame(['revoked', 'revoked', 'revoked'], array_column($once, 'status'));

        // 何度作り直しても同じ結果になる。
        (new ReadModelRebuilder)->rebuild(false);
        $this->assertSame($once, $this->integrationRows());
    }
}
