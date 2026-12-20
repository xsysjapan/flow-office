<?php

namespace Tests\Feature\Leave;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\EventSourcing\Rebuild\ReadModelRebuilder;
use App\Domain\PaidLeaveAccount\Commands\GrantPaidLeave;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\Feature\CompensatoryLeave\CompensatoryLeaveTestHelpers;
use Tests\Feature\EventSourcing\Concerns\BuildsReadModelRebuildFixtures;
use Tests\Support\ApprovesWorkflowRequests;
use Tests\TestCase;
use Tests\Support\GrantsApprovalPermission;

/**
 * 承認済みの休暇の取消の申請(段階③c)を含むReadModelを、空にして再生(作り直し)しても同じ状態になること。
 * 取消の申請が 承認(休暇の取消)・差戻し・取下げ・申請中 の4つの休暇を作り、休暇の申請の読み取りの列
 * (cancellation_*)・勤怠の休暇ビュー(cancellation_status)・ワークフローID→休暇申請の対応表の用途(purpose)・
 * 残数が再生で一致する。実際に全テーブルを空にして再生するので`DatabaseMigrations`(PeriodLeaveRebuildTestと同じ)。
 */
class LeaveCancellationRebuildTest extends TestCase
{
    use GrantsApprovalPermission;
    use ApprovesWorkflowRequests;
    use BuildsReadModelRebuildFixtures;
    use CompensatoryLeaveTestHelpers;
    use DatabaseMigrations;

    private const TABLES = [
        'paid_leave_requests' => ['updated_at', 'created_at'],
        'paid_leave_request_days' => ['id'],
        'paid_leave_usages' => ['id', 'updated_at', 'created_at'],
        'paid_leave_grants' => ['updated_at', 'created_at'],
        'attendance_day_leaves' => ['id', 'updated_at', 'created_at'],
        'leave_attendance_rate_leaves' => ['id'],
        'leave_request_workflow_links' => ['updated_at', 'created_at'],
    ];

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

    public function test_cancellation_requests_in_every_outcome_are_the_same_after_a_rebuild(): void
    {
        $employee = $this->createEventUser('Employee C');
        $approver = $this->createEventAdmin('Approver C');
        $workStyle = $this->makeCompensatoryWorkStyle();
        foreach (['2026-08-10', '2026-08-11', '2026-08-12', '2026-08-13'] as $date) {
            $this->makeCompensatoryWorkingDayShift($employee, $workStyle, $date);
        }
        app(CommandBus::class)->dispatch(new GrantPaidLeave($employee->id, '2025-07-01', '2027-06-30', 20.0, null));

        $ids = [];
        foreach (['2026-08-10', '2026-08-11', '2026-08-12', '2026-08-13'] as $date) {
            $id = $this->actingAsEventUser($employee)->postJson('/api/paid-leave/requests/workflow', [
                'dates' => [$date], 'leave_type' => 'full', 'approver_user_id' => $approver->id,
            ])->assertCreated()->json('id');
            $this->actingAsEventUser($approver)->approveRequest('paid_leave', $id)->assertOk();
            $ids[$date] = $id;
        }

        $workflowOf = function (string $requestId) use ($employee, $approver): string {
            return $this->actingAsEventUser($employee)->postJson("/api/paid-leave/requests/{$requestId}/cancellation-requests", [
                'approver_user_id' => $approver->id,
            ])->assertCreated()->json('cancellation.workflow_request_id');
        };

        // 08-10: 承認(休暇の取消) / 08-11: 差戻し / 08-12: 取下げ / 08-13: 申請中のまま。
        $approved = $workflowOf($ids['2026-08-10']);
        $returned = $workflowOf($ids['2026-08-11']);
        $withdrawn = $workflowOf($ids['2026-08-12']);
        $this->actingAsEventUser($approver)->postJson("/api/workflow-requests/{$approved}/approve")->assertOk();
        $this->actingAsEventUser($approver)->postJson("/api/workflow-requests/{$returned}/return", ['comment' => '見直し'])->assertOk();
        $this->actingAsEventUser($employee)->postJson("/api/workflow-requests/{$withdrawn}/cancel", ['reason' => '取りやめ'])->assertOk();
        $workflowOf($ids['2026-08-13']);

        $before = $this->snapshot();
        $statuses = collect($before['paid_leave_requests'])->mapWithKeys(fn ($row) => [$row['id'] => $row['status'].'/'.($row['cancellation_status'] ?? '-')]);
        $this->assertSame('cancelled/approved', $statuses[$ids['2026-08-10']]);
        $this->assertSame('approved/returned', $statuses[$ids['2026-08-11']]);
        $this->assertSame('approved/cancelled', $statuses[$ids['2026-08-12']]);
        $this->assertSame('approved/submitted', $statuses[$ids['2026-08-13']]);
        $this->assertSame(4, collect($before['leave_request_workflow_links'])->where('purpose', 'cancellation')->count());

        (new ReadModelRebuilder)->rebuild(false);

        $this->assertSame($before, $this->snapshot());
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function snapshot(): array
    {
        $result = [];
        foreach (self::TABLES as $table => $ignored) {
            $rows = DB::table($table)->get()->map(function ($row) use ($ignored) {
                $row = (array) $row;
                foreach ($ignored as $column) {
                    unset($row[$column]);
                }
                foreach (['work_date', 'target_date'] as $dateColumn) {
                    if (isset($row[$dateColumn])) {
                        $row[$dateColumn] = substr((string) $row[$dateColumn], 0, 10);
                    }
                }

                return $row;
            })->all();
            usort($rows, fn ($a, $b) => strcmp(json_encode($a), json_encode($b)));
            $result[$table] = $rows;
        }

        return $result;
    }
}
