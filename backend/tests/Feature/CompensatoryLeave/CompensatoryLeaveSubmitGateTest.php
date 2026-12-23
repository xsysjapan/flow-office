<?php

namespace Tests\Feature\CompensatoryLeave;

use App\Models\AttendanceMonth;
use App\Models\CompensatoryLeaveGrant;
use App\Models\CompensatoryLeaveUsage;
use App\Models\User;
use App\Models\WorkStyle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Support\ApprovesWorkflowRequests;
use Tests\TestCase;
use Tests\Support\GrantsApprovalPermission;

/**
 * 代休の提出時エラー(仕様 決定10・4.1)の業務シナリオテスト。月次勤怠の提出APIから始まる連鎖を通す。
 *
 * 提出月の日付の代休の消化で、提出で確定する付与と既存の確定付与を合わせた充当計画でも充当しきれない分が残れば、
 * 提出は422で拒否され、提出の全体(付与の確定・充当を含む)がロールバックされる。
 * 判定は付与の確定と同期Reactorによる再計画の後に、口座を読み直して行う(判定と充当の食い違いを作らない)。
 */
class CompensatoryLeaveSubmitGateTest extends TestCase
{
    use GrantsApprovalPermission;
    use ApprovesWorkflowRequests;
    use CompensatoryLeaveTestHelpers;
    use RefreshDatabase;

    /** 休日出勤(仮付与)を記録する。月次提出はしない。 */
    private function holidayWorkDay(User $employee, WorkStyle $workStyle, string $date): void
    {
        $this->makeCompensatoryHolidayShift($employee, $workStyle, $date);
        $this->recordCompensatoryAttendance($employee, $date, '09:00', '17:00', [
            ['start' => "{$date}T12:00:00+09:00", 'end' => "{$date}T13:00:00+09:00"],
        ]);
    }

    private function submitMonth(User $employee, User $approver, string $yearMonth = '2026-08'): TestResponse
    {
        return $this->actingAs($employee)->postJson("/api/attendance/months/{$yearMonth}/submit", [
            'approver_user_id' => $approver->id,
        ]);
    }

    private function monthStatus(User $employee, string $yearMonth = '2026-08'): ?string
    {
        return AttendanceMonth::query()->where('user_id', $employee->id)->where('year_month', $yearMonth)->value('status');
    }

    /** 提出済み(提出・承認済み)になっていないことを確かめる。 */
    private function assertMonthNotSubmitted(User $employee, string $yearMonth = '2026-08'): void
    {
        $this->assertFalse(in_array($this->monthStatus($employee, $yearMonth), ['submitted', 'approved', 'closed'], true));
    }

    private function usageOf(string $requestId): CompensatoryLeaveUsage
    {
        return CompensatoryLeaveUsage::query()->where('compensatory_leave_request_id', $requestId)->firstOrFail();
    }

    /** 7月の休日出勤を提出して確定付与を作る(期限なし)。 */
    private function confirmedGrantFromJuly(User $employee, User $approver): void
    {
        $workStyle = $this->makeCompensatoryWorkStyle();
        $this->holidayWorkDay($employee, $workStyle, '2026-07-11');
        $this->submitMonth($employee, $approver, '2026-07')->assertSuccessful();
    }

    public function test_same_month_leave_is_charged_by_the_holiday_work_of_the_same_month_on_submit(): void
    {
        // 休日出勤8/8(仮付与1.0日)と同月の代休8/20(承認済み・未充当1.0日)。提出で付与が確定し充当されるため提出は成功する(決定10のOK例)。
        $this->enableCompensatoryLeave();
        $employee = User::factory()->create();
        $approver = $this->createApprover();
        $workStyle = $this->makeCompensatoryWorkStyle();
        $this->holidayWorkDay($employee, $workStyle, '2026-08-08');

        $requestId = $this->requestCompensatoryLeave($employee, $approver, '2026-08-20');
        $this->approveRequest('compensatory_leave', $requestId, $approver)->assertOk();
        $this->assertEqualsWithDelta(1.0, (float) $this->usageOf($requestId)->unallocated_days, 0.0001);

        $this->submitMonth($employee, $approver)->assertSuccessful();

        $grant = CompensatoryLeaveGrant::query()->where('user_id', $employee->id)->firstOrFail();
        $this->assertSame('confirmed', $grant->status);
        $this->assertEqualsWithDelta(1.0, (float) $grant->used_days, 0.0001);
        $this->assertEqualsWithDelta(0.0, (float) $this->usageOf($requestId)->unallocated_days, 0.0001);
    }

    public function test_same_month_leave_without_any_grant_rejects_the_submit_and_changes_nothing(): void
    {
        // 付与が無く同月の代休だけ。充当できないため提出は422。提出済みにならず、付与も作られず、消化は未充当のまま残る。
        $this->enableCompensatoryLeave();
        $employee = User::factory()->create();
        $approver = $this->createApprover();
        $this->makeCompensatoryWorkStyle();

        $requestId = $this->requestCompensatoryLeave($employee, $approver, '2026-08-20');
        $this->approveRequest('compensatory_leave', $requestId, $approver)->assertOk();

        $response = $this->submitMonth($employee, $approver);

        $response->assertStatus(422);
        $this->assertStringContainsString('8月20日 1日', (string) $response->json('message'));
        $this->assertMonthNotSubmitted($employee);
        $this->assertSame(0, CompensatoryLeaveGrant::query()->where('user_id', $employee->id)->count());
        $usage = $this->usageOf($requestId);
        $this->assertTrue((bool) $usage->is_confirmed);
        $this->assertEqualsWithDelta(1.0, (float) $usage->unallocated_days, 0.0001);
    }

    public function test_holiday_work_in_an_unsubmitted_other_month_does_not_cover_the_usage_so_the_submit_is_rejected(): void
    {
        // 充当元の休日出勤(9/8)は未提出の別の月にある。8月の提出では付与が確定しないため、8/20の代休は充当できず422。
        $this->enableCompensatoryLeave();
        $employee = User::factory()->create();
        $approver = $this->createApprover();
        $workStyle = $this->makeCompensatoryWorkStyle();
        $this->holidayWorkDay($employee, $workStyle, '2026-09-08');

        $requestId = $this->requestCompensatoryLeave($employee, $approver, '2026-08-20');
        $this->approveRequest('compensatory_leave', $requestId, $approver)->assertOk();

        $response = $this->submitMonth($employee, $approver);

        $response->assertStatus(422);
        $this->assertStringContainsString('8月20日', (string) $response->json('message'));
        $this->assertMonthNotSubmitted($employee);
        // 9月の休日出勤の仮付与は8月の提出で確定しない。
        $this->assertSame('draft', CompensatoryLeaveGrant::query()->where('user_id', $employee->id)->firstOrFail()->status);
        $this->assertEqualsWithDelta(1.0, (float) $this->usageOf($requestId)->unallocated_days, 0.0001);
    }

    public function test_an_existing_confirmed_grant_covers_the_same_month_leave_and_the_submit_succeeds(): void
    {
        // 7月に確定済みの付与(1.0日)がある。8/20の代休(承認)は確定付与へ直接充当され、未充当は無いため8月の提出は成功する。
        $this->enableCompensatoryLeave();
        $employee = User::factory()->create();
        $approver = $this->createApprover();
        $this->confirmedGrantFromJuly($employee, $approver);

        $requestId = $this->requestCompensatoryLeave($employee, $approver, '2026-08-20');
        $this->approveRequest('compensatory_leave', $requestId, $approver)->assertOk();
        $this->assertEqualsWithDelta(0.0, (float) $this->usageOf($requestId)->unallocated_days, 0.0001);

        $this->submitMonth($employee, $approver)->assertSuccessful();

        $this->assertEqualsWithDelta(1.0, (float) CompensatoryLeaveGrant::query()->where('user_id', $employee->id)->firstOrFail()->used_days, 0.0001);
    }

    public function test_unallocated_usage_in_a_later_month_does_not_block_the_submit_of_this_month(): void
    {
        // 9/15の代休(承認済み・付与なしで未充当1.0日)。提出するのは8月。提出月外の未充当では提出を止めない(決定10)。
        $this->enableCompensatoryLeave();
        $employee = User::factory()->create();
        $approver = $this->createApprover();
        $this->makeCompensatoryWorkStyle();

        $requestId = $this->requestCompensatoryLeave($employee, $approver, '2026-09-15');
        $this->approveRequest('compensatory_leave', $requestId, $approver)->assertOk();

        $this->submitMonth($employee, $approver, '2026-08')->assertSuccessful();

        $this->assertEqualsWithDelta(1.0, (float) $this->usageOf($requestId)->unallocated_days, 0.0001);
    }

    public function test_resubmission_after_a_return_is_judged_again_and_rejected_when_the_usage_cannot_be_charged(): void
    {
        // 8/8の休日出勤と8/20の代休で提出 → 差戻し。差戻し後に8/25の代休を承認(付与は使用済みで充当できない)。
        // 再提出は同じ判定で422になり、月次は差戻しのまま、確定付与は変わらない。
        $this->enableCompensatoryLeave();
        $employee = User::factory()->create();
        $approver = $this->createApprover();
        $workStyle = $this->makeCompensatoryWorkStyle();
        $this->holidayWorkDay($employee, $workStyle, '2026-08-08');

        $firstRequestId = $this->requestCompensatoryLeave($employee, $approver, '2026-08-20');
        $this->approveRequest('compensatory_leave', $firstRequestId, $approver)->assertOk();
        $this->submitMonth($employee, $approver)->assertSuccessful();

        $monthId = AttendanceMonth::query()->where('user_id', $employee->id)->where('year_month', '2026-08')->value('id');
        $this->returnRequest('attendance_month', (string) $monthId, $approver, '不備')->assertOk()->assertJsonPath('status', 'returned');

        $secondRequestId = $this->requestCompensatoryLeave($employee, $approver, '2026-08-25');
        $this->approveRequest('compensatory_leave', $secondRequestId, $approver)->assertOk();

        $response = $this->submitMonth($employee, $approver);

        $response->assertStatus(422);
        $this->assertStringContainsString('8月25日', (string) $response->json('message'));
        $this->assertSame('returned', $this->monthStatus($employee));
        $grant = CompensatoryLeaveGrant::query()->where('user_id', $employee->id)->firstOrFail();
        $this->assertSame('confirmed', $grant->status);
        $this->assertEqualsWithDelta(1.0, (float) $grant->used_days, 0.0001);
    }

    public function test_a_rejected_submit_rolls_back_the_grant_confirmation_and_the_reallocation(): void
    {
        // 8/8の休日出勤(仮付与1.0日)に対し、8/20と8/25の代休を承認(両方とも承認時点では未充当)。
        // 提出では付与が確定し8/20へ充当されるが、8/25の1.0日が残るため422。提出の全体がロールバックされ、
        // 付与は仮付与のまま・8/20の充当も無かったことになる(提出のCommandは1トランザクション)。
        $this->enableCompensatoryLeave();
        $employee = User::factory()->create();
        $approver = $this->createApprover();
        $workStyle = $this->makeCompensatoryWorkStyle();
        $this->holidayWorkDay($employee, $workStyle, '2026-08-08');

        $firstRequestId = $this->requestCompensatoryLeave($employee, $approver, '2026-08-20');
        $this->approveRequest('compensatory_leave', $firstRequestId, $approver)->assertOk();
        $secondRequestId = $this->requestCompensatoryLeave($employee, $approver, '2026-08-25');
        $this->approveRequest('compensatory_leave', $secondRequestId, $approver)->assertOk();

        $response = $this->submitMonth($employee, $approver);

        $response->assertStatus(422);
        $this->assertStringContainsString('8月25日', (string) $response->json('message'));
        $this->assertMonthNotSubmitted($employee);
        $grant = CompensatoryLeaveGrant::query()->where('user_id', $employee->id)->firstOrFail();
        $this->assertSame('draft', $grant->status);
        $this->assertEqualsWithDelta(0.0, (float) $grant->used_days, 0.0001);
        $this->assertEqualsWithDelta(1.0, (float) $this->usageOf($firstRequestId)->unallocated_days, 0.0001);
        $this->assertEqualsWithDelta(1.0, (float) $this->usageOf($secondRequestId)->unallocated_days, 0.0001);
        $this->assertSame(0, $this->reallocationEventCountAfterRollback());
    }

    private function reallocationEventCountAfterRollback(): int
    {
        return \Illuminate\Support\Facades\DB::table('stored_events')
            ->where('event_class', 'compensatory_leave_account.unallocated_usage_allocated')
            ->count();
    }
}
