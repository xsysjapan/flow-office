<?php

namespace Tests\Feature\Leave;

use App\Models\User;
use App\Models\WorkStyle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ApprovesWorkflowRequests;
use Tests\TestCase;
use Tests\Support\GrantsApprovalPermission;
use Tests\Feature\CompensatoryLeave\CompensatoryLeaveTestHelpers;

/**
 * `GET /leave/balance/mine` の代休ブロックの未充当キー(`unallocated_days`・`unallocated_minutes`)の確認(仕様 段階2・API)。
 *
 * 未充当は取消以外の消化記録の合計。申請中は全量・承認済みは充当できなかった分(`MyCompensatoryLeaveUnallocatedQuery`)。
 * 残数(`total_remaining_*`)はこの分を確定付与の残と仮付与の合計から差し引いた値(下限0)。
 */
class LeaveBalanceCompensatoryUnallocatedTest extends TestCase
{
    use GrantsApprovalPermission;
    use ApprovesWorkflowRequests;
    use CompensatoryLeaveTestHelpers;
    use RefreshDatabase;

    /** @return array<string, mixed> */
    private function compensatoryBlock(User $employee): array
    {
        return $this->actingAs($employee)->getJson('/api/leave/balance/mine')->assertOk()->json('data.compensatory');
    }

    /** 7月の休日出勤を指定日数ぶん提出して、確定付与(期限なし)を作る。 */
    private function confirmedGrantsFromJuly(User $employee, User $approver, array $workDates): void
    {
        $workStyle = $this->makeCompensatoryWorkStyle();
        foreach ($workDates as $workDate) {
            $this->makeCompensatoryHolidayShift($employee, $workStyle, $workDate);
            $this->recordCompensatoryAttendance($employee, $workDate, '09:00', '17:00', [
                ['start' => "{$workDate}T12:00:00+09:00", 'end' => "{$workDate}T13:00:00+09:00"],
            ]);
        }
        $this->actingAs($employee)->postJson('/api/attendance/months/2026-07/submit', [
            'approver_user_id' => $approver->id,
        ])->assertSuccessful();
    }

    public function test_the_block_has_zero_unallocated_keys_when_there_is_no_usage(): void
    {
        $this->enableCompensatoryLeave();
        $employee = User::factory()->create();

        $block = $this->compensatoryBlock($employee);

        // 消化が無い: 未充当は0(日は小数、分は整数)。
        $this->assertEqualsWithDelta(0.0, $block['unallocated_days'], 0.0001);
        $this->assertSame(0, $block['unallocated_minutes']);
        $this->assertEqualsWithDelta(0.0, $block['total_remaining_days'], 0.0001);
    }

    public function test_a_designated_request_counts_its_full_amount_as_unallocated_and_leaves_the_remaining_at_zero(): void
    {
        // 確定付与が無く、8/20の代休を申請(申請中)。申請中は全量が未充当の需要として数えられる(承認前)。
        $this->enableCompensatoryLeave();
        $employee = User::factory()->create();
        $approver = $this->createApprover();
        $workStyle = $this->makeCompensatoryWorkStyle();
        $this->makeCompensatoryWorkingDayShift($employee, $workStyle, '2026-08-20');
        $this->actingAs($employee)->postJson('/api/compensatory-leave/requests/workflow', [
            'dates' => ['2026-08-20'],
            'leave_type' => 'full',
            'approver_user_id' => $approver->id,
            'reason' => '代休消化',
        ])->assertCreated();

        $block = $this->compensatoryBlock($employee);

        $this->assertEqualsWithDelta(1.0, $block['unallocated_days'], 0.0001);
        $this->assertSame(0, $block['unallocated_minutes']);
        $this->assertEqualsWithDelta(0.0, $block['total_remaining_days'], 0.0001);
    }

    public function test_an_approved_unallocated_usage_is_counted_and_not_charged_to_any_grant(): void
    {
        // 確定付与が無いまま8/20の代休を承認 → 充当できず未充当1.0日。残数は0(下限0)。
        $this->enableCompensatoryLeave();
        $employee = User::factory()->create();
        $approver = $this->createApprover();
        $workStyle = $this->makeCompensatoryWorkStyle();
        $this->makeCompensatoryWorkingDayShift($employee, $workStyle, '2026-08-20');
        $requestId = $this->actingAs($employee)->postJson('/api/compensatory-leave/requests/workflow', [
            'dates' => ['2026-08-20'],
            'leave_type' => 'full',
            'approver_user_id' => $approver->id,
            'reason' => '代休消化',
        ])->assertCreated()->json('id');
        $this->approveRequest('compensatory_leave', $requestId, $approver)->assertOk();

        $block = $this->compensatoryBlock($employee);

        $this->assertEqualsWithDelta(1.0, $block['unallocated_days'], 0.0001);
        $this->assertEqualsWithDelta(0.0, $block['total_remaining_days'], 0.0001);
    }

    public function test_the_unallocated_amount_is_subtracted_from_the_confirmed_remaining_in_the_total(): void
    {
        // 7月に2日の休日出勤を提出(確定付与2.0日)。8/20の代休を承認して1.0日充当(残1.0)。
        // 8/25の代休は申請中(全量1.0日が未充当の需要)。残数 = 残1.0 − 未充当1.0 = 0.0。未充当は1.0。
        $this->enableCompensatoryLeave();
        $employee = User::factory()->create();
        $approver = $this->createApprover();
        $this->confirmedGrantsFromJuly($employee, $approver, ['2026-07-11', '2026-07-12']);
        $workStyle = WorkStyle::query()->firstOrFail();

        $this->makeCompensatoryWorkingDayShift($employee, $workStyle, '2026-08-20');
        $approvedId = $this->actingAs($employee)->postJson('/api/compensatory-leave/requests/workflow', [
            'dates' => ['2026-08-20'], 'leave_type' => 'full', 'approver_user_id' => $approver->id, 'reason' => '代休消化',
        ])->assertCreated()->json('id');
        $this->approveRequest('compensatory_leave', $approvedId, $approver)->assertOk();

        $this->makeCompensatoryWorkingDayShift($employee, $workStyle, '2026-08-25');
        $this->actingAs($employee)->postJson('/api/compensatory-leave/requests/workflow', [
            'dates' => ['2026-08-25'], 'leave_type' => 'full', 'approver_user_id' => $approver->id, 'reason' => '代休消化',
        ])->assertCreated();

        $block = $this->compensatoryBlock($employee);

        $this->assertEqualsWithDelta(1.0, $block['unallocated_days'], 0.0001);
        $this->assertEqualsWithDelta(0.0, $block['total_remaining_days'], 0.0001);
    }

    public function test_an_hourly_request_is_counted_in_unallocated_minutes(): void
    {
        // 時間単位の申請(1時間・申請中)は分数の未充当として数える。日数の未充当は0。
        $this->enableCompensatoryLeave('hourly');
        $employee = User::factory()->create();
        $approver = $this->createApprover();
        $workStyle = $this->makeCompensatoryWorkStyle();
        $this->makeCompensatoryWorkingDayShift($employee, $workStyle, '2026-08-20');
        $this->actingAs($employee)->postJson('/api/compensatory-leave/requests/workflow', [
            'dates' => ['2026-08-20'],
            'leave_type' => 'hourly',
            'hours' => 1.0,
            'approver_user_id' => $approver->id,
            'reason' => '代休消化',
        ])->assertCreated();

        $block = $this->compensatoryBlock($employee);

        $this->assertSame(60, $block['unallocated_minutes']);
        $this->assertEqualsWithDelta(0.0, $block['unallocated_days'], 0.0001);
        $this->assertSame(0, $block['total_remaining_minutes']);
    }
}
