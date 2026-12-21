<?php

namespace Tests\Feature\Integration;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\EventSourcing\Rebuild\ReadModelRebuilder;
use App\Domain\EventSourcing\Rebuild\ReadModelTableLister;
use App\Domain\Workflow\Commands\ApproveWorkflowRequest;
use App\Domain\Workflow\Commands\CancelWorkflowRequest;
use App\Models\McpTrustRequestLink;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsMcpLinkRequests;
use Tests\Feature\EventSourcing\Concerns\BuildsReadModelRebuildFixtures;
use Tests\TestCase;

/**
 * `mcp_trust_request_links`(認定の依頼の対応表)はイベントから作り直せる。依頼中・承認済み・取り下げの行が
 * 作り直しの後も同じになる(docs/changesets/20261220-trusted-mcp-clients 段階B)。
 * 作り直しは外部キーの検査を切って全表を空にするため、既存の作り直しのテストと同じく`DatabaseMigrations`で行う。
 */
class McpTrustRequestLinkRebuildTest extends TestCase
{
    use BuildsMcpLinkRequests;
    use BuildsReadModelRebuildFixtures;
    use DatabaseMigrations;

    private const REQUEST_URL = '/api/users/me/integrations/mcp-link-requests/certification-requests';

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

    public function test_the_link_table_is_a_rebuild_target_and_the_event_store_is_not(): void
    {
        $tables = (new ReadModelTableLister)->tables(app_path('Domain'));

        $this->assertArrayHasKey('mcp_trust_request_links', $tables);
        $this->assertSame(['Integration/Projectors/McpTrustRequestLinkProjector.php'], $tables['mcp_trust_request_links']);
    }

    public function test_rebuilding_the_link_table_regenerates_the_same_requests(): void
    {
        $admin = $this->createEventAdmin('依頼 管理者');
        $employeeA = $this->createEventUser('依頼 社員A');
        $employeeB = $this->createEventUser('依頼 社員B');
        $employeeC = $this->createEventUser('依頼 社員C');

        $request = fn (User $user, array $claims, User $approver) => $this->actingAsEventUser($user)
            ->postJson(self::REQUEST_URL, [
                'request' => $this->mcpLinkRequest($claims),
                'approver_user_id' => $approver->id,
                'purpose' => '勤怠の打刻',
            ])->assertCreated()->json('data.workflow_request_id');

        // 承認済み(client-1)・取り下げ(client-2)・承認待ち(client-3)の3件。
        $approvedId = $request($employeeA, [], $admin);
        $withdrawnId = $request($employeeB, ['client_id' => 'client-2', 'client_name' => 'Other', 'redirect_host' => 'other.example.test'], $admin);
        $pendingId = $request($employeeC, ['client_id' => 'client-3', 'client_name' => 'Third', 'redirect_host' => 'third.example.test'], $admin);

        $bus = app(CommandBus::class);
        $bus->dispatch(new ApproveWorkflowRequest(workflowRequestId: $approvedId, approvedByUserId: $admin->id));
        $bus->dispatch(new CancelWorkflowRequest(workflowRequestId: $withdrawnId, cancelledByUserId: $employeeB->id, reason: '不要'));

        $before = $this->linkRows();
        $this->assertEqualsCanonicalizing([
            $approvedId => McpTrustRequestLink::STATUS_APPROVED,
            $withdrawnId => McpTrustRequestLink::STATUS_WITHDRAWN,
            $pendingId => McpTrustRequestLink::STATUS_PENDING,
        ], array_column($before, 'status', 'workflow_request_id'));

        // 行を壊してから、イベントから作り直す。同じ行が再生成される。
        DB::table('mcp_trust_request_links')->delete();
        $this->assertSame(0, McpTrustRequestLink::query()->count());
        (new ReadModelRebuilder)->rebuild(false);

        $this->assertEquals($before, $this->linkRows());
    }

    /** @return list<array<string, mixed>> */
    private function linkRows(): array
    {
        return DB::table('mcp_trust_request_links')->orderBy('workflow_request_id')->get()
            ->map(fn ($row) => (array) $row)->all();
    }
}
