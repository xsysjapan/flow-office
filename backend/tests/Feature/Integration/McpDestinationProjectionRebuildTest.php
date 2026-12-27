<?php

namespace Tests\Feature\Integration;

use App\Domain\EventSourcing\Rebuild\ReadModelRebuilder;
use App\Domain\EventSourcing\Rebuild\ReadModelTableLister;
use App\Models\IntegrationScopeType;
use App\Models\McpTrustedDestination;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsMcpLinkRequests;
use Tests\Feature\EventSourcing\Concerns\BuildsReadModelRebuildFixtures;
use Tests\TestCase;

/**
 * `mcp_trusted_destinations`と`application_integrations.redirect_uris`はイベントから作り直せる
 * (docs/changesets/20261227-trusted-destination 受け入れ条件 9・作り直し等価)。
 * 作り直しは外部キーの検査を切って全表を空にするため、`DatabaseMigrations`で行う(McpClientTrustProjectionRebuildTestと同じ)。
 */
class McpDestinationProjectionRebuildTest extends TestCase
{
    use BuildsMcpLinkRequests;
    use BuildsReadModelRebuildFixtures;
    use DatabaseMigrations;

    private const MUSE = 'https://agent.meta.ai/api/hatch/oauth/callback';

    private const OTHER = 'https://agent.meta.ai/api/other/callback';

    public function runDatabaseMigrations()
    {
        $this->runRebuildDatabaseMigrations();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureMcpLink();
        ReadModelRebuilder::clearHeartbeat();
        config(['read_model_rebuild.claim_wait_seconds' => 0]);
        $this->seedAccessControl();
    }

    protected function tearDown(): void
    {
        ReadModelRebuilder::clearHeartbeat();
        parent::tearDown();
    }

    public function test_the_destination_projection_is_a_rebuild_target_and_the_event_store_is_not(): void
    {
        $tables = (new ReadModelTableLister)->tables(app_path('Domain'));

        $this->assertArrayHasKey('mcp_trusted_destinations', $tables);
        $this->assertSame(['Integration/Projectors/McpDestinationTrustProjector.php'], $tables['mcp_trusted_destinations']);
        $this->assertArrayNotHasKey('stored_events', $tables);
    }

    public function test_rebuilding_after_trust_change_untrust_and_registration_regenerates_the_same_rows(): void
    {
        $admin = $this->createEventAdmin('接続先 管理者');
        $api = fn () => $this->actingAsEventUser($admin);

        $muse = $api()->postJson('/api/admin/mcp-destinations', ['redirect_uri' => self::MUSE, 'label' => 'Muse', 'refresh_token_policy' => 'reuse'])
            ->assertCreated()->json('data.destination_id');
        $other = $api()->postJson('/api/admin/mcp-destinations', ['redirect_uri' => self::OTHER, 'label' => 'Other'])
            ->assertCreated()->json('data.destination_id');
        $api()->patchJson('/api/admin/mcp-destinations/'.$other, ['refresh_token_policy' => 'reuse'])->assertOk();
        $api()->deleteJson('/api/admin/mcp-destinations/'.$muse)->assertNoContent();
        $api()->postJson('/api/admin/mcp-destinations', ['redirect_uri' => self::MUSE, 'label' => 'Muse again', 'refresh_token_policy' => 'rotate'])->assertCreated();

        // 連携の登録(署名のredirect_urisが連携の行に入る)。
        $api()->postJson('/api/users/me/integrations/mcp-link-codes', [
            'request' => $this->mcpLinkRequest(['client_id' => 'client-reg', 'redirect_uris' => [self::MUSE]]),
            'scopes' => [IntegrationScopeType::PROFILE_SELF_READ, IntegrationScopeType::ATTENDANCE_SELF_READ],
        ])->assertCreated();

        $before = $this->snapshot();
        $this->assertSame(2, McpTrustedDestination::query()->count());
        $this->assertSame([self::MUSE], json_decode((string) DB::table('application_integrations')->where('client_id', 'client-reg')->value('redirect_uris'), true));

        // 行を壊してから、イベントから作り直す。同じ行が再生成される。
        DB::table('mcp_trusted_destinations')->delete();
        DB::table('application_integrations')->update(['redirect_uris' => null]);
        (new ReadModelRebuilder)->rebuild(false);

        $this->assertEquals($before, $this->snapshot());
    }

    /**
     * @return array{destinations: array<int, array<string, mixed>>, integrations: array<int, array<string, mixed>>}
     */
    private function snapshot(): array
    {
        return [
            'destinations' => DB::table('mcp_trusted_destinations')->orderBy('destination_id')->get()->map(fn ($row) => (array) $row)->all(),
            'integrations' => DB::table('application_integrations')->orderBy('id')->get(['id', 'client_id', 'redirect_uris'])->map(fn ($row) => (array) $row)->all(),
        ];
    }
}
