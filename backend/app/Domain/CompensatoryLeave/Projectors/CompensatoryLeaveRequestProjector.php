<?php

namespace App\Domain\CompensatoryLeave\Projectors;

use App\Domain\CompensatoryLeave\Events\CompensatoryLeaveRequestApproved;
use App\Domain\CompensatoryLeave\Events\CompensatoryLeaveRequestCancelled;
use App\Domain\CompensatoryLeave\Events\CompensatoryLeaveRequested;
use App\Domain\CompensatoryLeave\Events\CompensatoryLeaveRequestResubmitted;
use App\Domain\CompensatoryLeave\Events\CompensatoryLeaveRequestReturned;
use App\Models\CompensatoryLeaveRequest;
use App\Models\CompensatoryLeaveRequestDay;
use App\Models\CompensatoryLeaveRequestStatus;
use Spatie\EventSourcing\EventHandlers\Projectors\Projector;

/**
 * compensatory_leave.*(申請系)イベントから compensatory_leave_requests を作成・更新する(休暇申請文脈のProjector。
 * 申請テーブルを更新できるのはこのProjectorだけ)。行の存在を前提とする更新は、行が無ければ何もしない(順序非依存)。
 * SpecialLeaveRequestProjectorと同じ形。
 */
class CompensatoryLeaveRequestProjector extends Projector
{
    public function onCompensatoryLeaveRequested(CompensatoryLeaveRequested $event): void
    {
        CompensatoryLeaveRequest::query()->updateOrCreate(
            ['id' => $event->aggregateRootUuid()],
            [
                'user_id' => $event->userId,
                'approver_user_id' => $event->approverUserId,
                'status' => CompensatoryLeaveRequestStatus::SUBMITTED,
                'leave_type' => $event->leaveType,
                'target_date' => $event->days()[0] ?? null,
                'hours' => $event->hours,
                'requested_days' => $event->requestedDays,
                'requested_minutes' => $event->requestedMinutes,
                'reason' => $event->reason,
                'request_group_id' => $event->requestGroupId,
                'submitted_at' => $event->createdAt(),
            ],
        );

        $this->replaceDays($event->aggregateRootUuid(), $event->days());
    }

    public function onCompensatoryLeaveRequestApproved(CompensatoryLeaveRequestApproved $event): void
    {
        CompensatoryLeaveRequest::query()->whereKey($event->aggregateRootUuid())->update([
            'status' => CompensatoryLeaveRequestStatus::APPROVED,
            'approved_at' => $event->createdAt(),
        ]);
    }

    public function onCompensatoryLeaveRequestReturned(CompensatoryLeaveRequestReturned $event): void
    {
        CompensatoryLeaveRequest::query()->whereKey($event->aggregateRootUuid())->update([
            'status' => CompensatoryLeaveRequestStatus::RETURNED,
            'returned_at' => $event->createdAt(),
        ]);
    }

    /** 差戻し後の再提出。申請中に戻す(新しい消化記録は残数側、勤怠の反映は勤怠側が作る)。 */
    public function onCompensatoryLeaveRequestResubmitted(CompensatoryLeaveRequestResubmitted $event): void
    {
        CompensatoryLeaveRequest::query()->whereKey($event->aggregateRootUuid())->update([
            'status' => CompensatoryLeaveRequestStatus::SUBMITTED,
        ]);
    }

    public function onCompensatoryLeaveRequestCancelled(CompensatoryLeaveRequestCancelled $event): void
    {
        CompensatoryLeaveRequest::query()->whereKey($event->aggregateRootUuid())->update([
            'status' => CompensatoryLeaveRequestStatus::CANCELLED,
            'cancelled_at' => $event->createdAt(),
        ]);
    }

    /**
     * 申請の日の子テーブルを、イベントの日の一覧に置き換える(同じイベントを再適用しても同じ状態)。
     *
     * @param  list<string>  $dates
     */
    private function replaceDays(string $requestId, array $dates): void
    {
        CompensatoryLeaveRequestDay::query()->where('request_id', $requestId)->delete();

        foreach ($dates as $date) {
            CompensatoryLeaveRequestDay::query()->create(['request_id' => $requestId, 'work_date' => $date]);
        }
    }
}
