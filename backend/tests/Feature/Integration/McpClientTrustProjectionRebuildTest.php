<?php

namespace Tests\Feature\Integration;

use App\Domain\EventSourcing\Rebuild\ReadModelRebuilder;
use App\Domain\EventSourcing\Rebuild\ReadModelTableLister;
use App\Models\McpTrustedClient;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsMcpLinkRequests;
use Tests\Feature\EventSourcing\Concerns\BuildsReadModelRebuildFixtures;
use Tests\TestCase;

/**
 * `mcp_trusted_clients`(認定アプリの一覧)はイベントから作り直せる(ReadModelの作り直しで同じ行が再生成される)。
 * 作り直しは外部キーの検査を切って全表を空にするため、SQLiteの外部キーを使う`RefreshDatabase`では動かない。
 * 既存の作り直しのテスト(`ReadModelRebuilderTest`)と同じく`DatabaseMigrations`で行う。
 */
class McpClientTrustProjectionRebuildTest extends TestCase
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

    public function test_the_projection_is_a_rebuild_target_and_the_event_store_is_not(): void
    {
        $tables = (new ReadModelTableLister)->tables(app_path('Domain'));

        $this->assertArrayHasKey('mcp_trusted_clients', $tables);
        $this->assertSame(['Integration/Projectors/McpClientTrustProjector.php'], $tables['mcp_trusted_clients']);
    }

    public function test_rebuilding_the_projection_regenerates_the_same_certified_clients(): void
    {
        // 管理者のグループ(SYSTEM_ADMINISTRATORS)の管理者ロールは、シーダーで全カタログ権限(mcp_client.trust を含む)を持つ。
        $admin = $this->createEventAdmin('認定 管理者');
        $this->assertTrue(DB::table('permissions')->where('code', 'mcp_client.trust')->exists());

        $certify = fn (array $claims) => $this->actingAsEventUser($admin)
            ->postJson('/api/users/me/integrations/mcp-link-requests/certify', ['request' => $this->mcpLinkRequest($claims)]);

        $certify([])->assertOk();
        $certify(['client_id' => 'client-2', 'client_name' => 'Other', 'redirect_host' => 'other.example.test'])->assertOk();
        $certify(['client_id' => 'client-3', 'client_name' => 'Third', 'redirect_host' => 'third.example.test'])->assertOk();
        $this->actingAsEventUser($admin)->postJson('/api/admin/mcp-clients/client-2/uncertify')->assertNoContent();

        $before = DB::table('mcp_trusted_clients')->orderBy('client_id')->get()->map(fn ($row) => (array) $row)->all();
        $this->assertSame(['client-1', 'client-3'], array_column($before, 'client_id'));

        // 行を壊してから、イベントから作り直す。同じ行が再生成される。
        DB::table('mcp_trusted_clients')->delete();
        $this->assertSame(0, McpTrustedClient::query()->count());
        (new ReadModelRebuilder)->rebuild(false);

        $after = DB::table('mcp_trusted_clients')->orderBy('client_id')->get()->map(fn ($row) => (array) $row)->all();
        $this->assertEquals($before, $after);
    }
}
