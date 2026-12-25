<?php

namespace App\Domain\PaidLeaveRequest\Projectors;

use App\Domain\PaidLeaveRequest\Events\PaidLeaveRequestLifecycleApproved;
use App\Domain\PaidLeaveRequest\Events\PaidLeaveRequestLifecycleCancelled;
use App\Domain\PaidLeaveRequest\Events\PaidLeaveRequestLifecycleCancellationEnded;
use App\Domain\PaidLeaveRequest\Events\PaidLeaveRequestLifecycleCancellationRequested;
use App\Domain\PaidLeaveRequest\Events\PaidLeaveRequestLifecycleRequested;
use App\Domain\PaidLeaveRequest\Events\PaidLeaveRequestLifecycleResubmitted;
use App\Domain\PaidLeaveRequest\Events\PaidLeaveRequestLifecycleReturned;
use App\Models\PaidLeaveRequest;
use App\Models\PaidLeaveRequestDay;
use App\Models\PaidLeaveRequestStatus;
use App\Domain\Leave\Support\LeaveCancellationRequestStatus;
use Spatie\EventSourcing\EventHandlers\Projectors\Projector;

/**
 * 有給申請の申請状態を `paid_leave_requests` に作る(休暇申請文脈のProjector。
 * 論点4・論点13・仕様確定事項C。.claude/skills/add-projection 参照)。
 *
 * 行のキーは有給申請ID(有給の申請集約ID=`paid_leave_request.*`の集約ID)。入力は
 * `paid_leave_request.*`だけで、口座(`paid_leave_account.*`)やワークフローのイベントは読まない。
 * 差戻し・取消でも行は削除せず statusを変える。
 *
 * 全て upsert/update で書くため、同じイベント列を再適用しても、空から再生成しても同じ状態になる。
 * 状態のイベントは行が無ければ何もしない(再生の順序に依存させない)。
 */
class PaidLeaveRequestProjector extends Projector
{
    public function onPaidLeaveRequestLifecycleRequested(PaidLeaveRequestLifecycleRequested $event): void
    {
        PaidLeaveRequest::query()->updateOrCreate(
            ['id' => $event->aggregateRootUuid()],
            [
                'user_id' => $event->userId,
                'approver_user_id' => $this->approverOf($event->approverUserId, $event->userId),
                'status' => PaidLeaveRequestStatus::SUBMITTED,
                'leave_type' => $event->leaveType,
                'target_date' => $event->days()[0] ?? null,
                'hours' => $event->hours,
                'requested_days' => $event->requestedDays,
                'reason' => $event->reason,
                'request_group_id' => $event->requestGroupId,
                'submitted_at' => $event->createdAt(),
                'approved_at' => null,
                'returned_at' => null,
                'cancelled_at' => null,
            ],
        );

        $this->replaceDays($event->aggregateRootUuid(), $event->days());
    }

    public function onPaidLeaveRequestLifecycleResubmitted(PaidLeaveRequestLifecycleResubmitted $event): void
    {
        $this->transition($event->aggregateRootUuid(), [
            'status' => PaidLeaveRequestStatus::SUBMITTED,
            'submitted_at' => $event->createdAt(),
            'is_rejection' => false,
        ]);
    }

    public function onPaidLeaveRequestLifecycleApproved(PaidLeaveRequestLifecycleApproved $event): void
    {
        $this->transition($event->aggregateRootUuid(), [
            'status' => PaidLeaveRequestStatus::APPROVED,
            'approved_at' => $event->createdAt(),
        ]);
    }

    public function onPaidLeaveRequestLifecycleReturned(PaidLeaveRequestLifecycleReturned $event): void
    {
        $this->transition($event->aggregateRootUuid(), [
            'status' => PaidLeaveRequestStatus::RETURNED,
            'is_rejection' => $event->isRejection,
            'returned_at' => $event->createdAt(),
        ]);
    }

    public function onPaidLeaveRequestLifecycleCancelled(PaidLeaveRequestLifecycleCancelled $event): void
    {
        $this->transition($event->aggregateRootUuid(), [
            'status' => PaidLeaveRequestStatus::CANCELLED,
            'cancelled_at' => $event->createdAt(),
        ]);
    }

    /**
     * 承認者が無い申請(承認不要時)は申請者をプレースホルダにする(コントローラの現行と同じ。
     * approver_user_idはNOT NULLの外部キーのため)。
     */
    private function approverOf(?string $approverUserId, string $userId): string
    {
        return $approverUserId ?? $userId;
    }

    /**
     * 既存行の状態を更新する。行が無ければ何もしない。
     *
     * @param  array<string, mixed>  $attributes
     */
    private function transition(string $requestId, array $attributes): void
    {
        PaidLeaveRequest::query()->whereKey($requestId)->update($attributes);
    }

    /**
     * 取消の申請(承認済みの休暇の取消。段階③c)の開始: 最新の取消の申請のワークフローIDと状態(submitted)を持つ。
     * 休暇の申請の状態(status)は変えない。
     */
    public function onPaidLeaveRequestLifecycleCancellationRequested(PaidLeaveRequestLifecycleCancellationRequested $event): void
    {
        PaidLeaveRequest::query()->whereKey($event->aggregateRootUuid())->update([
            'cancellation_workflow_request_id' => $event->workflowRequestId,
            'cancellation_status' => LeaveCancellationRequestStatus::SUBMITTED,
            'cancellation_is_rejection' => false,
        ]);
    }

    /** 取消の申請の終わり: 状態を approved / returned / cancelled にする(ワークフローIDは最新のまま残す)。 */
    public function onPaidLeaveRequestLifecycleCancellationEnded(PaidLeaveRequestLifecycleCancellationEnded $event): void
    {
        PaidLeaveRequest::query()->whereKey($event->aggregateRootUuid())->update([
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
        PaidLeaveRequestDay::query()->where('request_id', $requestId)->delete();

        foreach ($dates as $date) {
            PaidLeaveRequestDay::query()->create(['request_id' => $requestId, 'work_date' => $date]);
        }
    }
}
