<?php

namespace Tests\Feature\CompensatoryLeave;

use App\Models\AttendanceDay;
use App\Models\AttendanceMonth;
use App\Models\CompensatoryGrantDayViewAllocation;
use App\Models\CompensatoryLeaveGrant;
use App\Models\CompensatoryLeaveUsage;
use App\Models\CompensatoryLeaveUsageAllocation;
use App\Models\User;
use App\Models\WorkStyle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\ApprovesWorkflowRequests;
use Tests\TestCase;
use Tests\Support\GrantsApprovalPermission;

/**
 * 代休の未充当の消化の後充当(仕様 決定1〜5・7・11)の業務シナリオテスト(UI非依存。API操作から始まる連鎖を通す)。
 *
 * 休日出勤(仮付与)→同じ月の代休の申請・承認(確定付与が無いので未充当)→月次提出(付与の確定)→充当、を通し、
 * 代休口座・代休の日付ビュー・残数(`/leave/balance/mine`)が整合することを確かめる。
 */
class CompensatoryUnallocatedReallocationScenarioTest extends TestCase
{
    use GrantsApprovalPermission;
    use ApprovesWorkflowRequests;
    use CompensatoryLeaveTestHelpers;
    use RefreshDatabase;

    /** 休日出勤(仮付与)を記録する。月次提出はしない(提出は各テストで行う)。 */
    private function holidayWorkDay(User $employee, WorkStyle $workStyle, string $date): void
    {
        $this->makeCompensatoryHolidayShift($employee, $workStyle, $date);
        $this->recordCompensatoryAttendance($employee, $date, '09:00', '17:00', [
            ['start' => "{$date}T12:00:00+09:00", 'end' => "{$date}T13:00:00+09:00"],
        ]);
    }

    private function submitMonth(User $employee, User $approver, string $yearMonth = '2026-08'): void
    {
        $this->actingAs($employee)->postJson("/api/attendance/months/{$yearMonth}/submit", [
            'approver_user_id' => $approver->id,
        ])->assertSuccessful();
    }

    /** 残数(`/leave/balance/mine`の代休)。 */
    private function compensatoryBalance(User $employee): array
    {
        return $this->actingAs($employee)->getJson('/api/leave/balance/mine')->assertOk()->json('data.compensatory');
    }

    /** 申請の代休消化の記録(日付単位・1件)。 */
    private function usageOf(string $requestId): CompensatoryLeaveUsage
    {
        return CompensatoryLeaveUsage::query()->where('compensatory_leave_request_id', $requestId)->firstOrFail();
    }

    private function reallocationEventCount(): int
    {
        return DB::table('stored_events')->where('event_class', 'compensatory_leave_account.unallocated_usage_allocated')->count();
    }

    public function test_same_month_leave_is_unallocated_until_the_holiday_work_is_submitted_and_then_charged(): void
    {
        $this->enableCompensatoryLeave();
        $employee = User::factory()->create();
        $approver = $this->createApprover();
        $workStyle = $this->makeCompensatoryWorkStyle();
        $this->holidayWorkDay($employee, $workStyle, '2026-08-08');

        // 提出前: 休日出勤の仮付与1.0日。消化は無い。
        $balance = $this->compensatoryBalance($employee);
        $this->assertEqualsWithDelta(1.0, $balance['total_remaining_days'], 0.0001);
        $this->assertEqualsWithDelta(1.0, $balance['provisional_remaining_days'], 0.0001);

        // 申請中: 申請の全量(1.0日)が未充当の需要として数えられ、残数は0。付与の行の残は減らない(承認までは充当しない)。
        $requestId = $this->requestCompensatoryLeave($employee, $approver, '2026-08-20');
        $balance = $this->compensatoryBalance($employee);
        $this->assertEqualsWithDelta(0.0, $balance['total_remaining_days'], 0.0001);
        $this->assertEqualsWithDelta(0.0, $balance['provisional_remaining_days'], 0.0001);
        $grant = CompensatoryLeaveGrant::query()->where('user_id', $employee->id)->firstOrFail();
        $this->assertSame('draft', $grant->status);
        $this->assertEqualsWithDelta(1.0, (float) $grant->remaining_days, 0.0001);

        // 承認: 確定付与が無いので充当は0、未充当=全量(1.0日)。申請は拒否されず、残数は0のまま(二重に引かない)。
        $this->approveRequest('compensatory_leave', $requestId, $approver)->assertOk()->assertJsonPath('status', 'approved');
        $usage = $this->usageOf($requestId);
        $this->assertTrue((bool) $usage->is_confirmed);
        $this->assertEqualsWithDelta(1.0, (float) $usage->unallocated_days, 0.0001);
        $this->assertEqualsWithDelta(1.0, (float) $grant->refresh()->remaining_days, 0.0001);
        $balance = $this->compensatoryBalance($employee);
        $this->assertEqualsWithDelta(0.0, $balance['total_remaining_days'], 0.0001);
        $this->assertEqualsWithDelta(0.0, $balance['provisional_remaining_days'], 0.0001);
        $this->assertSame(0, $this->reallocationEventCount());

        // 月次提出: 休日出勤の付与が確定し、後から未充当の消化へ充当される(決定2)。
        $this->submitMonth($employee, $approver);

        $grant->refresh();
        $this->assertSame('confirmed', $grant->status);
        $this->assertEqualsWithDelta(0.0, (float) $grant->remaining_days, 0.0001);
        $this->assertEqualsWithDelta(1.0, (float) $grant->used_days, 0.0001);

        $usage->refresh();
        $this->assertEqualsWithDelta(0.0, (float) $usage->unallocated_days, 0.0001);
        $this->assertSame($grant->id, $usage->compensatory_leave_grant_id);
        $this->assertDatabaseHas('compensatory_leave_usage_allocations', [
            'usage_id' => $usage->usage_id,
            'grant_id' => $grant->id,
        ]);
        $this->assertEqualsWithDelta(1.0, (float) CompensatoryLeaveUsageAllocation::query()->where('usage_id', $usage->usage_id)->sum('allocated_days'), 0.0001);

        // 日付ビュー(勤怠側)にも充当が出る。
        $this->assertEqualsWithDelta(1.0, (float) CompensatoryGrantDayViewAllocation::query()->where('usage_id', $usage->usage_id)->sum('allocated_days'), 0.0001);

        // 残数: 確定付与の残0・未充当0で、残数は0(二重に引かない)。
        $balance = $this->compensatoryBalance($employee);
        $this->assertEqualsWithDelta(0.0, $balance['total_remaining_days'], 0.0001);
        $this->assertEqualsWithDelta(0.0, $balance['provisional_remaining_days'], 0.0001);
        $this->assertSame(1, $this->reallocationEventCount(), '再計画は口座単位で1件');
    }

    public function test_when_the_holiday_work_disappears_before_submission_the_usage_stays_unallocated_and_is_not_cancelled(): void
    {
        $this->enableCompensatoryLeave();
        $employee = User::factory()->create();
        $approver = $this->createApprover();
        $workStyle = $this->makeCompensatoryWorkStyle();
        $this->holidayWorkDay($employee, $workStyle, '2026-08-08');

        $requestId = $this->requestCompensatoryLeave($employee, $approver, '2026-08-20');
        $this->approveRequest('compensatory_leave', $requestId, $approver)->assertOk();
        $this->assertEqualsWithDelta(1.0, (float) $this->usageOf($requestId)->unallocated_days, 0.0001);

        // 休日出勤の実績を取り消す。下書きの付与は削除される(決定5)。
        $day = AttendanceDay::query()->where('user_id', $employee->id)->whereDate('work_date', '2026-08-08')->firstOrFail();
        $this->actingAs($employee)->putJson("/api/attendance/days/{$day->id}", [
            'actual_start_at' => null,
            'actual_end_at' => null,
            'breaks' => [],
            'reason' => '実績取消',
        ])->assertOk();
        $this->assertSame(0, CompensatoryLeaveGrant::query()->where('user_id', $employee->id)->count());

        // 提出は422で拒否される(仕様 決定10・4.1)。提出月(8月)の代休の充当先になる確定付与が無く、未充当が残るため。
        // 拒否されたので月次は提出されない(提出の全体がロールバックされる)。
        $response = $this->actingAs($employee)->postJson('/api/attendance/months/2026-08/submit', [
            'approver_user_id' => $approver->id,
        ]);
        $response->assertStatus(422);
        $this->assertStringContainsString('8月20日', (string) $response->json('message'));
        $this->assertNotSame('submitted', AttendanceMonth::query()->where('user_id', $employee->id)->where('year_month', '2026-08')->value('status'));

        // 自動で取り消さない(承認済みの休暇を勝手に消さない。原則13)。未充当は残る。
        $usage = $this->usageOf($requestId);
        $this->assertTrue((bool) $usage->is_confirmed);
        $this->assertEqualsWithDelta(1.0, (float) $usage->unallocated_days, 0.0001);

        // 残数は0に丸められ、負にはならない。
        $balance = $this->compensatoryBalance($employee);
        $this->assertEqualsWithDelta(0.0, $balance['total_remaining_days'], 0.0001);
        $this->assertEqualsWithDelta(0.0, $balance['provisional_remaining_days'], 0.0001);
        $this->assertSame(0, $this->reallocationEventCount());
    }

    public function test_returned_request_releases_its_unallocated_demand_and_the_new_request_is_charged_when_the_month_is_submitted(): void
    {
        $this->enableCompensatoryLeave();
        $employee = User::factory()->create();
        $approver = $this->createApprover();
        $workStyle = $this->makeCompensatoryWorkStyle();
        $this->holidayWorkDay($employee, $workStyle, '2026-08-08');

        $firstRequestId = $this->requestCompensatoryLeave($employee, $approver, '2026-08-20');
        $this->assertEqualsWithDelta(0.0, $this->compensatoryBalance($employee)['total_remaining_days'], 0.0001);

        // 差戻し: 申請中の需要が消え、残数は仮付与の1.0日に戻る。
        $this->returnRequest('compensatory_leave', $firstRequestId, $approver, '日付を見直してください')->assertOk();
        $this->assertSame(0, CompensatoryLeaveUsage::query()->where('compensatory_leave_request_id', $firstRequestId)->count());
        $balance = $this->compensatoryBalance($employee);
        $this->assertEqualsWithDelta(1.0, $balance['total_remaining_days'], 0.0001);
        $this->assertEqualsWithDelta(1.0, $balance['provisional_remaining_days'], 0.0001);

        // 別の日で申請・承認: 未充当=1.0日。提出で付与が確定し、その新しい消化へ充当される。
        $secondRequestId = $this->requestCompensatoryLeave($employee, $approver, '2026-08-21');
        $this->approveRequest('compensatory_leave', $secondRequestId, $approver)->assertOk();
        $this->assertEqualsWithDelta(1.0, (float) $this->usageOf($secondRequestId)->unallocated_days, 0.0001);

        $this->submitMonth($employee, $approver);

        $usage = $this->usageOf($secondRequestId);
        $this->assertEqualsWithDelta(0.0, (float) $usage->unallocated_days, 0.0001);
        $this->assertEqualsWithDelta(1.0, (float) CompensatoryLeaveUsageAllocation::query()->where('usage_id', $usage->usage_id)->sum('allocated_days'), 0.0001);
        $balance = $this->compensatoryBalance($employee);
        $this->assertEqualsWithDelta(0.0, $balance['total_remaining_days'], 0.0001);
        $this->assertEqualsWithDelta(0.0, $balance['provisional_remaining_days'], 0.0001);
    }

    public function test_grants_confirmed_together_by_one_submission_are_reallocated_in_one_event(): void
    {
        $this->enableCompensatoryLeave();
        $employee = User::factory()->create();
        $approver = $this->createApprover();
        $workStyle = $this->makeCompensatoryWorkStyle();
        // 休日出勤が2日(仮付与が2件)。両方とも同じ月の提出で確定する。
        $this->holidayWorkDay($employee, $workStyle, '2026-08-08');
        $this->holidayWorkDay($employee, $workStyle, '2026-08-09');

        // 1日分の代休を申請・承認(確定付与が無いので未充当=1.0日)。
        $requestId = $this->requestCompensatoryLeave($employee, $approver, '2026-08-20');
        $this->approveRequest('compensatory_leave', $requestId, $approver)->assertOk();
        $this->assertEqualsWithDelta(1.0, (float) $this->usageOf($requestId)->unallocated_days, 0.0001);

        $this->submitMonth($employee, $approver);

        // 2件の付与が確定しても、再計画は口座単位で1件だけ記録され、充当は1.0日分(残りの付与は残る)。
        $this->assertSame(1, $this->reallocationEventCount());
        $usage = $this->usageOf($requestId);
        $this->assertEqualsWithDelta(0.0, (float) $usage->unallocated_days, 0.0001);
        $this->assertEqualsWithDelta(1.0, (float) CompensatoryLeaveUsageAllocation::query()->where('usage_id', $usage->usage_id)->sum('allocated_days'), 0.0001);
        $this->assertSame(2, CompensatoryLeaveGrant::query()->where('user_id', $employee->id)->where('status', 'confirmed')->count());

        $balance = $this->compensatoryBalance($employee);
        $this->assertEqualsWithDelta(1.0, $balance['total_remaining_days'], 0.0001, '確定付与2件の残1.0日(充当1.0日を差し引いた残り)');
        $this->assertEqualsWithDelta(0.0, $balance['provisional_remaining_days'], 0.0001);
    }
}
