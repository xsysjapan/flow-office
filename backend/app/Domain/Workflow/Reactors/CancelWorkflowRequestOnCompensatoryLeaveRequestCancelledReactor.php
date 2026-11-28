<?php

namespace App\Domain\Workflow\Reactors;

use App\Domain\CompensatoryLeave\Events\CompensatoryLeaveRequestCancelled;
use App\Domain\EventSourcing\CommandBus;
use App\Domain\Workflow\Commands\CancelWorkflowRequest;
use App\Domain\Workflow\Support\WorkflowRequestNotificationContent;
use App\Models\WorkflowRequest;
use App\Models\WorkflowRequestStatus;
use Spatie\EventSourcing\EventHandlers\Reactors\Reactor;

/**
 * 代休申請の取消(`compensatory_leave.request_cancelled`)を受けて、対応するワークフローを取り消す。
 *
 * 申請中・差戻し中のワークフローだけを取り消す(承認済みは状態を変えない。設計原則13)。
 * viaReactor=trueのため本人チェックは行わず、既に取消済みなら何もしない(冪等)。
 * 特別休暇のCancelWorkflowRequestOnSpecialLeaveRequestCancelledReactorと同じ形。
 */
class CancelWorkflowRequestOnCompensatoryLeaveRequestCancelledReactor extends Reactor
{
    public function __construct(private readonly CommandBus $commandBus) {}

    public function onCompensatoryLeaveRequestCancelled(CompensatoryLeaveRequestCancelled $event): void
    {
        // 申請自身のワークフロー(申請中・差戻し中のものだけ)。
        $this->cancelWorkflow(
            WorkflowRequestNotificationContent::COMPENSATORY_LEAVE_REQUEST,
            $event,
            '代休申請が取り消されました。',
        );

        // 取消の申請中のワークフロー(承認済みの休暇の取消の申請)。休暇が別の経路(管理者の取消など)で取り消されたら、
        // 申請中の取消の申請を自動で取り下げる(逆方向の連携。取消の申請の承認による取消のときは承認済みで対象外)。
        $this->cancelWorkflow(
            WorkflowRequestNotificationContent::COMPENSATORY_LEAVE_CANCELLATION,
            $event,
            '代休申請が取り消されたため、取消の申請を取り下げました。',
        );
    }

    private function cancelWorkflow(string $subjectType, CompensatoryLeaveRequestCancelled $event, string $reason): void
    {
        $workflowRequest = WorkflowRequest::query()
            ->where('subject_type', $subjectType)
            ->where('subject_id', $event->aggregateRootUuid())
            ->whereIn('status', WorkflowRequestStatus::cancellable())
            ->first();

        if ($workflowRequest === null) {
            return;
        }

        $cancelledByUserId = $event->cancelledByUserId ?? $workflowRequest->applicant_user_id;

        $this->commandBus->dispatch(new CancelWorkflowRequest(
            workflowRequestId: $workflowRequest->id,
            cancelledByUserId: $cancelledByUserId,
            reason: $reason,
            viaReactor: true,
            initiatedByUserId: $cancelledByUserId,
        ));
    }
}
