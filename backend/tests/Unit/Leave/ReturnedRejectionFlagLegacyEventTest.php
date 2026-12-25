<?php

namespace Tests\Unit\Leave;

use App\Domain\Attendance\Events\AttendanceMonthReturned;
use App\Domain\CompensatoryLeave\Events\CompensatoryLeaveRequestCancellationEnded;
use App\Domain\CompensatoryLeave\Events\CompensatoryLeaveRequestReturned;
use App\Domain\ExpenseClaim\Events\ExpenseClaimReturned;
use App\Domain\PaidLeaveRequest\Events\PaidLeaveRequestLifecycleCancellationEnded;
use App\Domain\PaidLeaveRequest\Events\PaidLeaveRequestLifecycleReturned;
use App\Domain\ShiftSwap\Events\ShiftSwapRequestReturned;
use App\Domain\SpecialLeave\Events\SpecialLeaveRequestCancellationEnded;
use App\Domain\SpecialLeave\Events\SpecialLeaveRequestReturned;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\EventSourcing\EventSerializers\EventSerializer;
use Spatie\EventSourcing\StoredEvents\ShouldBeStored;
use Tests\TestCase;

/**
 * 業務側の差戻しの印(isRejection。changeset 20261224-rejection-display-business)の既定値を確かめる。
 *
 * 印を足す前に保存された差戻しのイベントは isRejection を持たない。それを読み戻す(Spatieの再生成と同じ
 * デシリアライズ)と、既定値 false(差戻し)になること。印が true のイベントは true のまま読めること。
 */
class ReturnedRejectionFlagLegacyEventTest extends TestCase
{
    /**
     * 業務側の差戻し・取消の終わりの9イベントを、印を持たない旧形式の保存データ(JSON)から読み戻す。
     *
     * @return array<string, array{0: class-string<ShouldBeStored>, 1: array<string, mixed>}>
     */
    public static function returnedEvents(): array
    {
        return [
            'paid_leave_request.returned' => [PaidLeaveRequestLifecycleReturned::class, [
                'returnedByUserId' => 'approver-1', 'comment' => '見直し', 'userId' => 'employee-1',
            ]],
            'paid_leave_request.cancellation_ended' => [PaidLeaveRequestLifecycleCancellationEnded::class, [
                'userId' => 'employee-1', 'workflowRequestId' => 'wf-1', 'outcome' => 'returned', 'endedByUserId' => 'approver-1',
            ]],
            'special_leave.request_returned' => [SpecialLeaveRequestReturned::class, [
                'returnedByUserId' => 'approver-1', 'comment' => '見直し', 'userId' => 'employee-1', 'targetDate' => '2026-08-10',
                'specialLeaveTypeId' => '1', 'leaveType' => 'full', 'hours' => null, 'requestedDays' => 1.0,
            ]],
            'special_leave.cancellation_ended' => [SpecialLeaveRequestCancellationEnded::class, [
                'userId' => 'employee-1', 'workflowRequestId' => 'wf-1', 'outcome' => 'returned', 'endedByUserId' => 'approver-1',
            ]],
            'compensatory_leave.request_returned' => [CompensatoryLeaveRequestReturned::class, [
                'returnedByUserId' => 'approver-1', 'comment' => '見直し', 'userId' => 'employee-1',
            ]],
            'compensatory_leave.cancellation_ended' => [CompensatoryLeaveRequestCancellationEnded::class, [
                'userId' => 'employee-1', 'workflowRequestId' => 'wf-1', 'outcome' => 'returned', 'endedByUserId' => 'approver-1',
            ]],
            'shift_swap.request_returned' => [ShiftSwapRequestReturned::class, [
                'returnedByUserId' => 'approver-1', 'comment' => '見直し',
            ]],
            'attendance_month.returned' => [AttendanceMonthReturned::class, [
                'returnedByUserId' => 'approver-1', 'comment' => '打刻を確認してください',
            ]],
            'expense_claim.returned' => [ExpenseClaimReturned::class, [
                'returnedByUserId' => 'approver-1', 'comment' => '領収書を確認してください',
            ]],
        ];
    }

    #[DataProvider('returnedEvents')]
    public function test_an_event_saved_before_the_flag_existed_reads_back_as_a_return(string $eventClass, array $properties): void
    {
        $serializer = app(EventSerializer::class);

        // 印を足す前の保存データ: isRejection の項目が無い。
        $legacyJson = json_encode($properties, JSON_THROW_ON_ERROR);
        $restored = $serializer->deserialize($eventClass, $legacyJson, 1);

        $this->assertInstanceOf($eventClass, $restored);
        $this->assertFalse($restored->isRejection, 'isRejection が無い旧イベントは差戻し(false)として読む');
    }

    #[DataProvider('returnedEvents')]
    public function test_an_event_saved_with_the_flag_reads_back_with_the_same_value(string $eventClass, array $properties): void
    {
        $serializer = app(EventSerializer::class);
        $rejected = $serializer->deserialize($eventClass, json_encode($properties + ['isRejection' => true], JSON_THROW_ON_ERROR), 1);
        $returned = $serializer->deserialize($eventClass, json_encode($properties + ['isRejection' => false], JSON_THROW_ON_ERROR), 1);

        $this->assertTrue($rejected->isRejection);
        $this->assertFalse($returned->isRejection);
    }
}
