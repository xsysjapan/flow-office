<?php

namespace App\Domain\SpecialLeave\Reactors;

use App\Domain\SpecialLeave\Commands\EndSpecialLeaveCancellationRequest;
use App\Domain\SpecialLeave\Commands\RequestSpecialLeaveCancellation;
use App\Domain\EventSourcing\CommandBus;
use App\Domain\Leave\Support\LeaveCancellationRequestStatus;
use App\Domain\LeaveRequestLink\LeaveRequestWorkflowLinks;
use App\Domain\Workflow\Events\WorkflowRequestApproved;
use App\Domain\Workflow\Events\WorkflowRequestCancelled;
use App\Domain\Workflow\Events\WorkflowRequestDrafted;
use App\Domain\Workflow\Events\WorkflowRequestRejected;
use App\Domain\Workflow\Events\WorkflowRequestReturned;
use App\Domain\Workflow\Support\WorkflowRequestNotificationContent;
use App\Models\LeaveRequestWorkflowLink;
use Spatie\EventSourcing\EventHandlers\Reactors\Reactor;

/**
 * 承認済みの特別休暇の取消の申請のワークフロー(subject_type=special_leave_cancellation。subject_idは元の特別休暇申請のID)の
 * イベントを、特別休暇申請の集約へのCommandに変換する(特別休暇の文脈のReactor。原則15。段階③c)。
 * 特別休暇申請自身のワークフローを受けるSpecialLeaveRequestOnWorkflowRequestReactorとは購読を分け、取消の申請のワークフローの
 * 差戻し・取下げ・承認が元の特別休暇申請の連鎖(差戻し・取消・承認)に作用しないようにしている。
 * ワークフローIDから特別休暇申請を特定するのは対応表の取消の申請の行(LeaveRequestWorkflowLinks::findCancellation)だけで、
 * workflow_requestsは読まない。
 *
 * - drafted: 取消の申請を開始する(`RequestSpecialLeaveCancellation`。承認済み・取消の申請中でない・申請者本人は集約が判定する)。
 * - approved: 取消の申請の承認(`EndSpecialLeaveCancellationRequest` outcome=approved。集約が続けて特別休暇を取り消す)。
 * - returned: 差戻し(outcome=returned。特別休暇は承認済みのまま)。
 * - cancelled: 取下げ・特別休暇の取消に伴う自動の取下げ(outcome=cancelled。特別休暇は変えない)。
 *
 * 全てviaReactor=trueで発行し、起点の操作者(initiatedByUserId)をイベントの操作者IDから引き継ぐ。
 */
class SpecialLeaveCancellationOnWorkflowRequestReactor extends Reactor
{
    public function __construct(
        private readonly CommandBus $commandBus,
        private readonly LeaveRequestWorkflowLinks $links,
    ) {}

    public function onWorkflowRequestDrafted(WorkflowRequestDrafted $event): void
    {
        if ($event->subjectType !== WorkflowRequestNotificationContent::SPECIAL_LEAVE_CANCELLATION
            || $event->subjectId === null
        ) {
            return;
        }

        $this->commandBus->dispatch(new RequestSpecialLeaveCancellation(
            specialLeaveRequestId: $event->subjectId,
            requestedByUserId: $event->applicantUserId,
            workflowRequestId: $event->aggregateRootUuid(),
            approverUserId: $event->approverUserId,
            reason: $event->formData['reason'] ?? null,
            viaReactor: true,
            initiatedByUserId: $event->applicantUserId,
        ));
    }

    public function onWorkflowRequestApproved(WorkflowRequestApproved $event): void
    {
        $this->end($event->aggregateRootUuid(), LeaveCancellationRequestStatus::APPROVED, $event->approvedByUserId);
    }

    public function onWorkflowRequestReturned(WorkflowRequestReturned $event): void
    {
        $this->end($event->aggregateRootUuid(), LeaveCancellationRequestStatus::RETURNED, $event->returnedByUserId);
    }

    /** 却下は差戻しと同じ状態にし、却下の印(isRejection)を立てる(outcome=returned。changeset 20261224-rejection-final-state)。 */
    public function onWorkflowRequestRejected(WorkflowRequestRejected $event): void
    {
        $this->end($event->aggregateRootUuid(), LeaveCancellationRequestStatus::RETURNED, $event->rejectedByUserId, isRejection: true);
    }

    public function onWorkflowRequestCancelled(WorkflowRequestCancelled $event): void
    {
        $this->end($event->aggregateRootUuid(), LeaveCancellationRequestStatus::CANCELLED, $event->cancelledByUserId);
    }

    private function end(string $workflowRequestId, string $outcome, ?string $actorUserId, bool $isRejection = false): void
    {
        $link = $this->links->findCancellation($workflowRequestId);

        if ($link === null || $link['leave_kind'] !== LeaveRequestWorkflowLink::KIND_SPECIAL) {
            return;
        }

        $this->commandBus->dispatch(new EndSpecialLeaveCancellationRequest(
            specialLeaveRequestId: $link['leave_request_id'],
            workflowRequestId: $workflowRequestId,
            outcome: $outcome,
            endedByUserId: $actorUserId,
            isRejection: $isRejection,
            viaReactor: true,
            initiatedByUserId: $actorUserId,
        ));
    }
}
