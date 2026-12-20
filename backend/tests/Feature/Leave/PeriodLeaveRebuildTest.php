<?php

namespace Tests\Feature\Leave;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\EventSourcing\Rebuild\EventRestorabilityChecker;
use App\Domain\EventSourcing\Rebuild\ReadModelRebuilder;
use App\Domain\PaidLeaveAccount\Commands\GrantPaidLeave;
use App\Models\SystemSetting;
use App\Models\WorkStyle;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\CompensatoryLeave\CompensatoryLeaveTestHelpers;
use Tests\Feature\EventSourcing\Concerns\BuildsReadModelRebuildFixtures;
use Tests\Support\DraftsLegacySiblingLeaveRequests;
use Tests\Support\ApprovesWorkflowRequests;
use Tests\TestCase;
use Tests\Support\GrantsApprovalPermission;

/**
 * 期間・複数日の休暇申請(段階③b)を含むReadModelを、空にして再生(作り直し)しても同じ状態になること。
 * 旧イベント(`dates`が無く`targetDate`だけを持つ申請のイベント)の申請と、既存の兄弟の申請(request_group_id)も含める。
 * 実際に全テーブルを空にして再生するので`DatabaseMigrations`(後始末はReadModelRebuilderTestと同じ)。
 */
class PeriodLeaveRebuildTest extends TestCase
{
    use GrantsApprovalPermission;
    use ApprovesWorkflowRequests;
    use BuildsReadModelRebuildFixtures;
    use CompensatoryLeaveTestHelpers;
    use DatabaseMigrations;
    use DraftsLegacySiblingLeaveRequests;

    /** 作り直しの前後で比べる、休暇の申請に関わるReadModel。 */
    private const TABLES = [
        'paid_leave_requests' => ['updated_at', 'created_at'],
        'paid_leave_request_days' => ['id'],
        'paid_leave_usages' => ['id', 'updated_at', 'created_at'],
        'paid_leave_grants' => ['updated_at', 'created_at'],
        'attendance_day_leaves' => ['id', 'updated_at', 'created_at'],
        'leave_attendance_rate_leaves' => ['id'],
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

    public function test_period_old_event_and_sibling_requests_are_the_same_after_a_rebuild(): void
    {
        $employee = $this->createEventUser('Employee P');
        $approver = $this->createEventAdmin('Approver P');
        $workStyle = $this->makeCompensatoryWorkStyle();
        foreach (['2026-08-10', '2026-08-11', '2026-08-12', '2026-08-13', '2026-08-14', '2026-08-17'] as $date) {
            $this->makeCompensatoryWorkingDayShift($employee, $workStyle, $date);
        }
        app(CommandBus::class)->dispatch(new GrantPaidLeave($employee->id, '2025-07-01', '2027-06-30', 20.0, null));

        // 期間の申請(承認不要)・旧イベントの申請・既存の兄弟の申請(承認が必要な設定の承認)。
        SystemSetting::current()->update(['paid_leave_requires_approval' => false]);
        $periodId = $this->actingAsEventUser($employee)->postJson('/api/paid-leave/requests', ['dates' => ['2026-08-10', '2026-08-12'], 'leave_type' => 'full'])->assertCreated()->json('id');
        $oldId = $this->actingAsEventUser($employee)->postJson('/api/paid-leave/requests', ['dates' => ['2026-08-11'], 'leave_type' => 'am_half'])->assertCreated()->json('id');
        SystemSetting::current()->update(['paid_leave_requires_approval' => true]);
        $groupId = (string) Str::uuid();
        $siblingIds = [
            $this->draftLegacySiblingLeaveRequest('paid', $employee->id, $approver->id, '2026-08-13', $groupId),
            $this->draftLegacySiblingLeaveRequest('paid', $employee->id, $approver->id, '2026-08-14', $groupId),
        ];
        $this->actingAsEventUser($approver)->approveRequest('paid_leave', $siblingIds[0])->assertOk();

        // 旧イベントにする: 申請のイベントから`dates`を取り除く(旧イベントは`targetDate`だけを持つ)。
        $row = DB::table('stored_events')->where('aggregate_uuid', $oldId)->where('event_class', 'paid_leave_request.requested')->first();
        $properties = json_decode($row->event_properties, true);
        $this->assertSame(['2026-08-11'], $properties['dates']);
        unset($properties['dates']);
        DB::table('stored_events')->where('id', $row->id)->update(['event_properties' => json_encode($properties)]);
        $this->assertSame([], (new EventRestorabilityChecker)->checkTable('stored_events'));

        $before = $this->snapshot();
        $this->assertCount(2, $before['paid_leave_request_days'] ? array_filter($before['paid_leave_request_days'], fn ($r) => $r['request_id'] === $periodId) : []);

        (new ReadModelRebuilder)->rebuild(false);

        $this->assertSame($before, $this->snapshot());
        // 旧イベントの申請は1日の申請のまま、日の子テーブル・休暇ビューが作り直される。
        $this->assertSame(['2026-08-11'], array_column(array_filter($this->snapshot()['paid_leave_request_days'], fn ($r) => $r['request_id'] === $oldId), 'work_date'));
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
                if (isset($row['work_date'])) {
                    $row['work_date'] = substr((string) $row['work_date'], 0, 10);
                }
                if (isset($row['target_date'])) {
                    $row['target_date'] = substr((string) $row['target_date'], 0, 10);
                }

                return $row;
            })->all();
            usort($rows, fn ($a, $b) => strcmp(json_encode($a), json_encode($b)));
            $result[$table] = $rows;
        }

        return $result;
    }
}
