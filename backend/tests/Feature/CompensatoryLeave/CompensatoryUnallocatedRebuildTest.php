<?php

namespace Tests\Feature\CompensatoryLeave;

use App\Domain\EventSourcing\Rebuild\ReadModelRebuilder;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\Feature\EventSourcing\Concerns\BuildsReadModelRebuildFixtures;
use Tests\Support\ApprovesWorkflowRequests;
use Tests\Support\GrantsApprovalPermission;
use Tests\TestCase;

/**
 * 未充当の消化の後充当(付与確定時の再計画)を含む代休の読み取りモデルを、空にして再生(作り直し)しても同じ状態になること
 * (仕様 7. 受け入れ条件「履歴型再生成・Projectorリビルドで同じ結果になる」)。
 *
 * 実際に全テーブルを空にして再生するので`DatabaseMigrations`(LeaveCancellationRebuildTestと同じ)。利用者はイベントで作る。
 */
class CompensatoryUnallocatedRebuildTest extends TestCase
{
    use ApprovesWorkflowRequests;
    use BuildsReadModelRebuildFixtures;
    use CompensatoryLeaveTestHelpers;
    use DatabaseMigrations;
    use GrantsApprovalPermission;

    public function runDatabaseMigrations()
    {
        $this->runRebuildDatabaseMigrations();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->clearRebuildHeartbeat();
        $this->seedAccessControl();
    }

    protected function tearDown(): void
    {
        $this->clearRebuildHeartbeat();
        parent::tearDown();
    }

    public function test_compensatory_read_models_are_the_same_after_a_rebuild_with_a_reallocated_usage(): void
    {
        $this->enableCompensatoryLeave();
        $employee = $this->createEventUser('Employee D');
        $approver = $this->createEventAdmin('Approver D');
        $workStyle = $this->makeCompensatoryWorkStyle();
        $this->makeCompensatoryHolidayShift($employee, $workStyle, '2026-08-08');
        $this->recordCompensatoryAttendance($employee, '2026-08-08', '09:00', '17:00', [
            ['start' => '2026-08-08T12:00:00+09:00', 'end' => '2026-08-08T13:00:00+09:00'],
        ]);

        // 同じ月に申請・承認(未充当)→月次提出で付与が確定し、後から充当される。
        $requestId = $this->requestCompensatoryLeave($employee, $approver, '2026-08-20');
        $this->approveRequest('compensatory_leave', $requestId, $approver)->assertOk();
        $this->actingAs($employee)->postJson('/api/attendance/months/2026-08/submit', [
            'approver_user_id' => $approver->id,
        ])->assertSuccessful();

        $this->assertSame(1, DB::table('stored_events')->where('event_class', 'compensatory_leave_account.unallocated_usage_allocated')->count());
        $before = $this->compensatorySnapshot();
        $this->assertEqualsWithDelta(1.0, (float) DB::table('compensatory_leave_usage_allocations')->sum('allocated_days'), 0.0001);

        (new ReadModelRebuilder)->rebuild(false);

        $this->assertSame($before, $this->compensatorySnapshot());
    }

    /**
     * 代休の読み取りモデルの内容(自動採番・時刻の列を除く)。順序は内容で揃える。
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function compensatorySnapshot(): array
    {
        $result = [];

        foreach ([
            'compensatory_leave_grants',
            'compensatory_leave_usages',
            'compensatory_leave_usage_allocations',
            'compensatory_grant_day_views',
            'compensatory_grant_day_view_allocations',
        ] as $table) {
            $result[$table] = DB::table($table)->get()
                ->map(function ($row) {
                    $row = (array) $row;
                    unset($row['id'], $row['created_at'], $row['updated_at']);

                    return array_map(fn ($value) => is_numeric($value) ? (float) $value : $value, $row);
                })
                ->sortBy(fn (array $row) => json_encode($row))
                ->values()
                ->all();
        }

        return $result;
    }
}
