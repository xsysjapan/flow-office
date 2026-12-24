<?php

namespace App\Domain\CompensatoryLeave\Projectors;

use App\Domain\CompensatoryLeave\Events\CompensatoryLeaveRequestApproved;
use App\Domain\CompensatoryLeave\Events\CompensatoryLeaveRequestCancelled;
use App\Domain\CompensatoryLeave\Events\CompensatoryLeaveRequestCancellationEnded;
use App\Domain\CompensatoryLeave\Events\CompensatoryLeaveRequestCancellationRequested;
use App\Domain\CompensatoryLeave\Events\CompensatoryLeaveRequested;
use App\Domain\CompensatoryLeave\Events\CompensatoryLeaveRequestResubmitted;
use App\Domain\CompensatoryLeave\Events\CompensatoryLeaveRequestReturned;
use App\Models\CompensatoryLeaveRequest;
use App\Models\CompensatoryLeaveRequestDay;
use App\Models\CompensatoryLeaveRequestStatus;
use App\Domain\Leave\Support\LeaveCancellationRequestStatus;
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
            'is_rejection' => $event->isRejection,
            'returned_at' => $event->createdAt(),
        ]);
    }

    /** 差戻し後の再提出。申請中に戻す(新しい消化記録は残数側、勤怠の反映は勤怠側が作る)。 */
    public function onCompensatoryLeaveRequestResubmitted(CompensatoryLeaveRequestResubmitted $event): void
    {
        CompensatoryLeaveRequest::query()->whereKey($event->aggregateRootUuid())->update([
            'status' => CompensatoryLeaveRequestStatus::SUBMITTED,
            'is_rejection' => false,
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
     * 取消の申請(承認済みの休暇の取消。段階③c)の開始: 最新の取消の申請のワークフローIDと状態(submitted)を持つ。
     * 休暇の申請の状態(status)は変えない。
     */
    public function onCompensatoryLeaveRequestCancellationRequested(CompensatoryLeaveRequestCancellationRequested $event): void
    {
        CompensatoryLeaveRequest::query()->whereKey($event->aggregateRootUuid())->update([
            'cancellation_workflow_request_id' => $event->workflowRequestId,
            'cancellation_status' => LeaveCancellationRequestStatus::SUBMITTED,
            'cancellation_is_rejection' => false,
        ]);
    }

    /** 取消の申請の終わり: 状態を approved / returned / cancelled にする(ワークフローIDは最新のまま残す)。 */
    public function onCompensatoryLeaveRequestCancellationEnded(CompensatoryLeaveRequestCancellationEnded $event): void
    {
        CompensatoryLeaveRequest::query()->whereKey($event->aggregateRootUuid())->update([
            'cancellation_workflow_request_id' => $event->workflowRequestId,
            'cancellation_status' => $event->outcome,
            'cancellation_is_rejection' => $event->isRejection,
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
