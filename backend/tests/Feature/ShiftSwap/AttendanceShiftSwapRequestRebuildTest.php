<?php

namespace Tests\Feature\ShiftSwap;

use App\Domain\Attendance\Services\LeaveApprovalGuard;
use App\Domain\EventSourcing\Exceptions\DomainRuleException;
use App\Domain\EventSourcing\Rebuild\ReadModelRebuilder;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\Feature\EventSourcing\Concerns\BuildsReadModelRebuildFixtures;
use Tests\Support\ApprovesWorkflowRequests;
use Tests\TestCase;

/**
 * 勤怠の振替休日ビュー(attendance_shift_swap_requests)を空にして再生(作り直し)しても同じ状態になり、
 * 申請中の振替休日が復元されて月次勤怠の提出ガードが効くこと(変更セット20261205-month-submit-guard-and-shiftswap-reactor)。
 * 実際に全テーブルを空にして再生するので`DatabaseMigrations`(LeaveCancellationRebuildTestと同じ)。
 */
class AttendanceShiftSwapRequestRebuildTest extends TestCase
{
    use ApprovesWorkflowRequests;
    use BuildsReadModelRebuildFixtures;
    use DatabaseMigrations;
    use ShiftSwapScheduleHelpers;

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

    /** @return list<array<string, mixed>> */
    private function snapshot(): array
    {
        $rows = DB::table('attendance_shift_swap_requests')->get()->map(function ($row) {
            $row = (array) $row;
            unset($row['id'], $row['created_at'], $row['updated_at']);
            $row['target_date'] = substr((string) $row['target_date'], 0, 10);
            $row['substitute_date'] = substr((string) $row['substitute_date'], 0, 10);

            return $row;
        })->all();
        usort($rows, fn ($a, $b) => strcmp(json_encode($a), json_encode($b)));

        return $rows;
    }

    public function test_the_view_is_the_same_after_a_rebuild_and_the_pending_request_blocks_the_month_submission_again(): void
    {
        $employee = $this->createEventUser('Employee S');
        $approver = $this->createEventAdmin('Approver S');
        $this->swapWeek($employee, $this->swapWorkStyle());

        // 申請中のまま(8月16日→8月24日)・承認済み(8月16日→8月12日。承認で入れ替わった後の別の申請は作れないので、承認→取消の順に別の日で確認する)。
        $pending = $this->actingAsEventUser($employee)->postJson('/api/shift-swap/requests/workflow', [
            'target_date' => '2026-08-16', 'substitute_date' => '2026-08-24', 'approver_user_id' => $approver->id,
        ])->assertCreated()->json('id');
        // 承認者としての操作はイベントで作った利用者のまま行う(ヘルパーの$actorは渡さない。TestCase::actingAsは役割を直接書くため)。
        $this->actingAsEventUser($approver)->approveRequest('shift_swap_request', $pending)->assertOk();

        $returned = $this->actingAsEventUser($employee)->postJson('/api/shift-swap/requests/workflow', [
            'target_date' => '2026-08-24', 'substitute_date' => '2026-08-13', 'approver_user_id' => $approver->id,
        ])->assertCreated()->json('id');
        $this->actingAsEventUser($approver)->returnRequest('shift_swap_request', $returned, comment: '見直し')->assertOk();

        $cancelled = $this->actingAsEventUser($employee)->postJson('/api/shift-swap/requests/workflow', [
            'target_date' => '2026-08-24', 'substitute_date' => '2026-08-14', 'approver_user_id' => $approver->id,
        ])->assertCreated()->json('id');
        $this->actingAsEventUser($employee)->postJson("/api/shift-swap/requests/{$cancelled}/cancel")->assertOk();

        $stillPending = $this->actingAsEventUser($employee)->postJson('/api/shift-swap/requests/workflow', [
            'target_date' => '2026-08-24', 'substitute_date' => '2026-09-02', 'approver_user_id' => $approver->id,
        ])->assertCreated()->json('id');

        $before = $this->snapshot();
        $statuses = collect($before)->pluck('status', 'request_id');
        $this->assertSame('approved', $statuses[$pending]);
        $this->assertSame('returned', $statuses[$returned]);
        $this->assertSame('cancelled', $statuses[$cancelled]);
        $this->assertSame('pending', $statuses[$stillPending]);

        (new ReadModelRebuilder)->rebuild(false);

        $this->assertSame($before, $this->snapshot());

        // 復元された申請中の振替休日(8月24日→9月2日)が、両方の月の提出を拒む。承認・差戻し・取消の申請だけの月は拒まない。
        $guard = app(LeaveApprovalGuard::class);
        foreach (['2026-08', '2026-09'] as $month) {
            try {
                $guard->ensureApproved($employee->id, $month);
                $this->fail("{$month} の提出が拒まれていない");
            } catch (DomainRuleException $e) {
                $this->assertStringContainsString('振替休日', $e->getMessage());
            }
        }
        $guard->ensureApproved($employee->id, '2026-10');
        $guard->ensureApproved(User::factory()->create()->id, '2026-08');
    }
}
