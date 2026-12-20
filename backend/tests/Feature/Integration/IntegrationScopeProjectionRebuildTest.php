<?php

namespace Tests\Feature\Integration;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\EventSourcing\Rebuild\ReadModelRebuilder;
use App\Domain\Integration\Commands\ChangeIntegrationScopes;
use App\Domain\Integration\Commands\RegisterIntegration;
use App\Models\IntegrationClientType;
use App\Models\IntegrationScopeType;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsMcpLinkRequests;
use Tests\Feature\EventSourcing\Concerns\BuildsReadModelRebuildFixtures;
use Tests\TestCase;

/**
 * integration_scopes(許可する操作)と、連携の追加項目(client_id・is_client_verified・claim_scopes)は、
 * イベントから作り直せる(changesets/20261220-integration-scope-edit 決定2・8)。
 * 作り直しは全表を空にするため、既存の作り直しのテスト(McpClientTrustProjectionRebuildTest)と同じく`DatabaseMigrations`で行う。
 */
class IntegrationScopeProjectionRebuildTest extends TestCase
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
     * @return array<string, array<int, string>>
     */
    private function scopesByIntegration(): array
    {
        $rows = DB::table('integration_scopes')->orderBy('integration_id')->get(['integration_id', 'scope']);

        return $rows->groupBy('integration_id')->map(fn ($group) => collect($group)->pluck('scope')->sort()->values()->all())->all();
    }

    private function integrationRows(): array
    {
        return DB::table('application_integrations')->orderBy('id')
            ->get(['id', 'status', 'client_type', 'client_name', 'owner_user_id', 'client_id', 'is_client_verified', 'claim_scopes'])
            ->map(fn ($row) => (array) $row)->all();
    }

    public function test_rebuilding_regenerates_the_scopes_and_the_mcp_columns(): void
    {
        $owner = $this->createEventUser('連携 太郎');
        $bus = app(CommandBus::class);

        $personal = $bus->dispatch(new RegisterIntegration(
            ownerUserId: $owner->id, clientType: IntegrationClientType::API_CLIENT, clientName: 'API', purpose: null,
            scopes: [IntegrationScopeType::PROFILE_SELF_READ], registeredByUserId: $owner->id,
        ))['integration'];
        $mcp = $bus->dispatch(new RegisterIntegration(
            ownerUserId: $owner->id, clientType: IntegrationClientType::MCP_CLIENT, clientName: 'Claude', purpose: null,
            scopes: [IntegrationScopeType::PROFILE_SELF_READ, IntegrationScopeType::ATTENDANCE_SELF_READ], registeredByUserId: $owner->id,
            operationRoute: 'mcp', clientId: 'client-1', isClientVerified: true,
            claimScopes: [IntegrationScopeType::PROFILE_SELF_READ, IntegrationScopeType::ATTENDANCE_SELF_READ, IntegrationScopeType::ATTENDANCE_SELF_CLOCK],
        ))['integration'];

        $bus->dispatch(new ChangeIntegrationScopes(
            integrationId: $personal->id, scopes: [IntegrationScopeType::ATTENDANCE_SELF_READ], changedByUserId: $owner->id,
        ));
        $bus->dispatch(new ChangeIntegrationScopes(
            integrationId: $mcp->id, scopes: [IntegrationScopeType::PROFILE_SELF_READ, IntegrationScopeType::ATTENDANCE_SELF_CLOCK], changedByUserId: $owner->id,
        ));

        $scopesBefore = $this->scopesByIntegration();
        $rowsBefore = $this->integrationRows();
        $this->assertSame(
            [IntegrationScopeType::ATTENDANCE_SELF_CLOCK, IntegrationScopeType::PROFILE_SELF_READ],
            $scopesBefore[$mcp->id],
        );
        $mcpRow = collect($rowsBefore)->firstWhere('id', $mcp->id);
        $this->assertSame(['client-1', true, [IntegrationScopeType::PROFILE_SELF_READ, IntegrationScopeType::ATTENDANCE_SELF_READ, IntegrationScopeType::ATTENDANCE_SELF_CLOCK]],
            [$mcpRow['client_id'], (bool) $mcpRow['is_client_verified'], json_decode($mcpRow['claim_scopes'], true)]);

        // 行を壊してから、イベントから作り直す。同じ結果になる(何度作り直しても同じ)。
        DB::table('integration_scopes')->delete();
        DB::table('application_integrations')->delete();
        (new ReadModelRebuilder)->rebuild(false);
        $this->assertSame($scopesBefore, $this->scopesByIntegration());
        $this->assertSame($rowsBefore, $this->integrationRows());

        (new ReadModelRebuilder)->rebuild(false);
        $this->assertSame($scopesBefore, $this->scopesByIntegration());
    }
}
