<?php

namespace Tests\Feature\Integration;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\EventSourcing\Rebuild\ReadModelFingerprinter;
use App\Domain\EventSourcing\Rebuild\ReadModelRebuilder;
use App\Domain\Integration\Commands\DisableIntegration;
use App\Domain\Integration\Commands\EnableIntegration;
use App\Domain\Integration\Commands\RegisterIntegration;
use App\Domain\Integration\Commands\ReissueIntegrationToken;
use App\Domain\Integration\Commands\RevokeIntegration;
use App\Domain\Integration\Support\IntegrationRevocationReason;
use App\Models\IntegrationClientType;
use App\Models\IntegrationScopeType;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\Feature\EventSourcing\Concerns\BuildsReadModelRebuildFixtures;
use Tests\TestCase;

/**
 * 連携の失効後の`personal_access_token_id`は、イベントから作り直しても NULL になる。
 * 失効時にトークンを削除すると、外部キー(nullOnDelete)でライブの列だけがNULLになり、イベントには残らない。
 * Projectorの再生は失効イベントを読んで列をNULLにし、ライブと同じ結果を再現する
 * (changesets/20261226-integration-revoked-token-id)。
 */
class IntegrationRevokedTokenIdRebuildTest extends TestCase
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
            ->get(['id', 'status', 'revoked_reason', 'owner_user_id', 'client_type', 'personal_access_token_id'])
            ->map(fn ($row) => (array) $row)->all();
    }

    /**
     * @return array<string, int|null> 連携ID => personal_access_token_id
     */
    private function tokenIds(): array
    {
        return collect($this->integrationRows())->pluck('personal_access_token_id', 'id')->all();
    }

    private function register(string $name, string $ownerId): object
    {
        return app(CommandBus::class)->dispatch(new RegisterIntegration(
            ownerUserId: $ownerId, clientType: IntegrationClientType::API_CLIENT, clientName: $name, purpose: null,
            scopes: [IntegrationScopeType::PROFILE_SELF_READ], registeredByUserId: $ownerId,
        ))['integration'];
    }

    /** イベントから作り直す(行を壊してから、Projectorを空から再生する)。 */
    private function rebuildFromEvents(): void
    {
        DB::table('application_integrations')->delete();
        (new ReadModelRebuilder)->rebuild(false);
    }

    public function test_rebuilding_after_revocation_keeps_the_token_id_null(): void
    {
        $owner = $this->createEventUser('失効 太郎');
        $integration = $this->register('失効', $owner->id);
        app(CommandBus::class)->dispatch(new RevokeIntegration(integrationId: $integration->id, revokedByUserId: $owner->id, reason: IntegrationRevocationReason::USER));

        $live = $this->integrationRows();
        $this->assertNull($live[0]['personal_access_token_id']);

        $this->rebuildFromEvents();

        $rebuilt = $this->integrationRows();
        $this->assertSame('revoked', $rebuilt[0]['status']);
        $this->assertNull($rebuilt[0]['personal_access_token_id']);
        $this->assertSame($live, $rebuilt);
    }

    public function test_rebuilding_after_reissue_and_revocation_keeps_the_token_id_null(): void
    {
        $owner = $this->createEventUser('再発行 太郎');
        $bus = app(CommandBus::class);
        $integration = $this->register('再発行後失効', $owner->id);

        $bus->dispatch(new ReissueIntegrationToken(integrationId: $integration->id, reissuedByUserId: $owner->id));
        $reissuedTokenId = DB::table('application_integrations')->where('id', $integration->id)->value('personal_access_token_id');
        $this->assertNotNull($reissuedTokenId);

        // 再発行の新しいトークンIDはイベントから再生できる(失効前の時点)。
        $this->rebuildFromEvents();
        $this->assertSame($reissuedTokenId, $this->tokenIds()[$integration->id]);

        $bus->dispatch(new RevokeIntegration(integrationId: $integration->id, revokedByUserId: $owner->id, reason: IntegrationRevocationReason::USER));
        $live = $this->integrationRows();
        $this->assertNull($live[0]['personal_access_token_id']);

        $this->rebuildFromEvents();

        $this->assertNull($this->integrationRows()[0]['personal_access_token_id']);
        $this->assertSame($live, $this->integrationRows());
    }

    public function test_rebuilding_keeps_the_token_id_of_active_and_disabled_integrations(): void
    {
        $owner = $this->createEventUser('有効無効 太郎');
        $bus = app(CommandBus::class);
        $active = $this->register('有効', $owner->id);
        $disabled = $this->register('無効化中', $owner->id);
        $reEnabled = $this->register('無効→有効', $owner->id);
        $reissued = $this->register('再発行', $owner->id);

        $bus->dispatch(new DisableIntegration(integrationId: $disabled->id, disabledByUserId: $owner->id));
        $bus->dispatch(new DisableIntegration(integrationId: $reEnabled->id, disabledByUserId: $owner->id));
        $bus->dispatch(new EnableIntegration(integrationId: $reEnabled->id, enabledByUserId: $owner->id));
        $bus->dispatch(new ReissueIntegrationToken(integrationId: $reissued->id, reissuedByUserId: $owner->id));

        $before = $this->tokenIds();
        $this->assertCount(4, array_filter($before, fn ($id) => $id !== null));

        $this->rebuildFromEvents();

        $this->assertSame($before, $this->tokenIds());
        $this->assertNotNull($this->tokenIds()[$active->id]);
        $this->assertNotNull($this->tokenIds()[$disabled->id]);
    }

    public function test_rebuilding_a_state_with_a_revoked_integration_keeps_the_fingerprint_of_application_integrations(): void
    {
        $owner = $this->createEventUser('指紋 太郎');
        $bus = app(CommandBus::class);
        $revoked = $this->register('失効', $owner->id);
        $reissuedThenRevoked = $this->register('再発行後失効', $owner->id);
        $this->register('有効', $owner->id);

        $bus->dispatch(new ReissueIntegrationToken(integrationId: $reissuedThenRevoked->id, reissuedByUserId: $owner->id));
        // 失効は RevokeIntegrationHandler 経由(トークンを実際に削除する)。
        $bus->dispatch(new RevokeIntegration(integrationId: $revoked->id, revokedByUserId: $owner->id, reason: IntegrationRevocationReason::USER));
        $bus->dispatch(new RevokeIntegration(integrationId: $reissuedThenRevoked->id, revokedByUserId: $owner->id, reason: IntegrationRevocationReason::USER));

        $before = (new ReadModelFingerprinter)->fingerprint('application_integrations');

        $dry = (new ReadModelRebuilder)->rebuild(true);
        $row = collect($dry['tables'])->firstWhere('table', 'application_integrations');
        $this->assertNotNull($row);
        $this->assertFalse($row['changed'], 'application_integrations は試し実行の作り直しで変わらない');

        (new ReadModelRebuilder)->rebuild(false);

        $this->assertSame($before, (new ReadModelFingerprinter)->fingerprint('application_integrations'));
    }
}
