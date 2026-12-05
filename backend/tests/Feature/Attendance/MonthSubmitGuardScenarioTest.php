<?php

namespace Tests\Feature\Attendance;

use App\Domain\Attendance\Services\LeaveApprovalGuard;
use App\Domain\EventSourcing\CommandBus;
use App\Domain\EventSourcing\Exceptions\DomainRuleException;
use App\Domain\PaidLeaveAccount\Commands\GrantPaidLeave;
use App\Models\AttendanceMonth;
use App\Models\User;
use App\Models\WorkStyle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\CompensatoryLeave\CompensatoryLeaveTestHelpers;
use Tests\Feature\ShiftSwap\ShiftSwapScheduleHelpers;
use Tests\Support\CreatesSpecialLeaveTypes;
use Tests\TestCase;

/**
 * 月次勤怠の提出ガード(LeaveApprovalGuard)のシナリオテスト(変更セット20261205-month-submit-guard-and-shiftswap-reactor)。
 * 有給・特別休暇・代休・振替休日のいずれかが申請中の月は提出が422になり、承認・差戻し・取消で解消すると提出できる。
 * 取消の申請中は従来どおり拒否される。状態は全て申請・承認のAPIで作る(ReadModelへ直接書かない)。
 */
class MonthSubmitGuardScenarioTest extends TestCase
{
    use CompensatoryLeaveTestHelpers;
    use CreatesSpecialLeaveTypes;
    use RefreshDatabase;
    use ShiftSwapScheduleHelpers;

    private const LEAVE_MESSAGE = '対象月に承認待ちの休暇申請があります。承認・差戻し・取下げを済ませてから月次勤怠を提出してください。';

    private const SWAP_MESSAGE = '対象月に承認待ちの振替休日申請があります。承認・差戻し・取下げを済ませてから月次勤怠を提出してください。';

    /** @return array{0: User, 1: User} */
    private function people(): array
    {
        return [User::factory()->create(), User::factory()->create()];
    }

    private function submit(User $employee, User $approver, string $month = '2026-08')
    {
        return $this->actingAs($employee)->postJson("/api/attendance/months/{$month}/submit", ['approver_user_id' => $approver->id]);
    }

    private function assertSubmitBlocked(User $employee, User $approver, string $message, string $month = '2026-08'): void
    {
        $this->submit($employee, $approver, $month)->assertUnprocessable()->assertJsonPath('message', $message);
        $this->assertSame(0, AttendanceMonth::query()->where('user_id', $employee->id)->where('year_month', $month)->count());
    }

    public function test_a_submitted_special_leave_blocks_the_month_submission_until_it_is_returned(): void
    {
        [$employee, $approver] = $this->people();
        $workStyle = $this->makeCompensatoryWorkStyle();
        $this->makeCompensatoryWorkingDayShift($employee, $workStyle, '2026-08-10');
        $type = $this->createSpecialLeaveType(['name' => '誕生日休暇', 'is_active' => true, 'requires_grant' => false]);

        $requestId = $this->actingAs($employee)->postJson('/api/special-leave/requests/workflow', [
            'special_leave_type_id' => $type->id, 'target_date' => '2026-08-10', 'leave_type' => 'full', 'approver_user_id' => $approver->id,
        ])->assertCreated()->json('id');

        $this->assertSubmitBlocked($employee, $approver, self::LEAVE_MESSAGE);

        $this->actingAs($approver)->postJson("/api/special-leave/requests/{$requestId}/return", ['comment' => '見直し'])->assertOk();

        $this->submit($employee, $approver)->assertSuccessful()->assertJsonPath('status', 'submitted');
    }

    public function test_a_submitted_compensatory_leave_blocks_the_month_submission_until_it_is_returned(): void
    {
        [$employee, $approver] = $this->people();
        $this->holidayWorkGrantedAndConfirmed($employee);
        $requestId = $this->requestCompensatoryLeave($employee, $approver, '2026-09-10');

        $this->assertSubmitBlocked($employee, $approver, self::LEAVE_MESSAGE, '2026-09');

        $this->actingAs($approver)->postJson("/api/compensatory-leave/requests/{$requestId}/return", ['comment' => '見直し'])->assertOk();

        $this->submit($employee, $approver, '2026-09')->assertSuccessful()->assertJsonPath('status', 'submitted');
    }

    public function test_a_pending_shift_swap_blocks_both_months_until_it_is_cancelled(): void
    {
        [$employee, $approver] = $this->people();
        $this->swapWeek($employee, $this->swapWorkStyle());
        // 月をまたぐ振替: 対象日は8月、振替先日は9月。
        $requestId = $this->requestSwap($employee, $approver, '2026-08-16', '2026-09-01');

        $this->assertSubmitBlocked($employee, $approver, self::SWAP_MESSAGE, '2026-08');
        $this->assertSubmitBlocked($employee, $approver, self::SWAP_MESSAGE, '2026-09');

        // 他の月は拒まれない。
        app(LeaveApprovalGuard::class)->ensureApproved($employee->id, '2026-10');
        app(LeaveApprovalGuard::class)->ensureApproved($employee->id, '2026-07');

        $this->actingAs($employee)->postJson("/api/shift-swap/requests/{$requestId}/cancel")->assertOk();

        $this->submit($employee, $approver, '2026-08')->assertSuccessful()->assertJsonPath('status', 'submitted');
        $this->submit($employee, $approver, '2026-09')->assertSuccessful()->assertJsonPath('status', 'submitted');
    }

    public function test_the_substitute_date_alone_in_the_month_blocks_it_and_a_return_releases_it(): void
    {
        [$employee, $approver] = $this->people();
        $this->swapWeek($employee, $this->swapWorkStyle());
        $requestId = $this->requestSwap($employee, $approver, '2026-08-16', '2026-09-01');

        $this->assertSubmitBlocked($employee, $approver, self::SWAP_MESSAGE, '2026-09');

        $this->actingAs($approver)->postJson("/api/shift-swap/requests/{$requestId}/return", ['comment' => '見直し'])->assertOk();

        $this->submit($employee, $approver, '2026-09')->assertSuccessful();
    }

    public function test_an_approved_shift_swap_does_not_block_the_month_submission(): void
    {
        [$employee, $approver] = $this->people();
        $this->swapWeek($employee, $this->swapWorkStyle());
        $requestId = $this->requestSwap($employee, $approver, '2026-08-16', '2026-08-24');

        $this->assertSubmitBlocked($employee, $approver, self::SWAP_MESSAGE);

        $this->actingAs($approver)->postJson("/api/shift-swap/requests/{$requestId}/approve")->assertOk();

        $this->submit($employee, $approver)->assertSuccessful()->assertJsonPath('status', 'submitted');
    }

    public function test_the_guard_also_runs_in_the_command_handler_not_only_in_the_controller(): void
    {
        [$employee, $approver] = $this->people();
        $this->swapWeek($employee, $this->swapWorkStyle());
        $this->requestSwap($employee, $approver, '2026-08-16', '2026-08-24');

        $this->expectException(DomainRuleException::class);
        $this->expectExceptionMessage(self::SWAP_MESSAGE);

        app(CommandBus::class)->dispatch(new \App\Domain\Attendance\Commands\SubmitAttendanceMonth(
            userId: $employee->id,
            yearMonth: '2026-08',
            approverUserId: $approver->id,
        ));
    }

    public function test_a_leave_cancellation_request_still_blocks_the_month_submission(): void
    {
        [$employee, $approver] = $this->people();
        $workStyle = $this->makeCompensatoryWorkStyle();
        $this->makeCompensatoryWorkingDayShift($employee, $workStyle, '2026-08-10');
        app(CommandBus::class)->dispatch(new GrantPaidLeave($employee->id, '2025-07-01', '2027-06-30', 10.0, null));
        $requestId = $this->actingAs($employee)->postJson('/api/paid-leave/requests/workflow', [
            'target_date' => '2026-08-10', 'leave_type' => 'full', 'approver_user_id' => $approver->id,
        ])->assertCreated()->json('id');
        $this->actingAs($approver)->postJson("/api/paid-leave/requests/{$requestId}/approve")->assertOk();
        $this->actingAs($employee)->postJson("/api/paid-leave/requests/{$requestId}/cancellation-requests", [
            'approver_user_id' => $approver->id,
        ])->assertCreated();

        $this->assertSubmitBlocked(
            $employee,
            $approver,
            '対象月に取消を申請中の休暇があります。取消の申請の承認・差戻しを済ませてから月次勤怠を提出してください。',
        );
    }
}
