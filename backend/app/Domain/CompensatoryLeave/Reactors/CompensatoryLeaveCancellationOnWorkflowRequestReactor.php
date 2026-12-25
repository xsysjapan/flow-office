<?php

namespace App\Domain\CompensatoryLeave\Reactors;

use App\Domain\CompensatoryLeave\Commands\EndCompensatoryLeaveCancellationRequest;
use App\Domain\CompensatoryLeave\Commands\RequestCompensatoryLeaveCancellation;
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
 * 承認済みの代休の取消の申請のワークフロー(subject_type=compensatory_leave_cancellation。subject_idは元の代休申請のID)の
 * イベントを、代休申請の集約へのCommandに変換する(代休の文脈のReactor。原則15。段階③c)。
 * 代休申請自身のワークフローを受けるCompensatoryLeaveRequestOnWorkflowRequestReactorとは購読を分け、取消の申請のワークフローの
 * 差戻し・取下げ・承認が元の代休申請の連鎖(差戻し・取消・承認)に作用しないようにしている。
 * ワークフローIDから代休申請を特定するのは対応表の取消の申請の行(LeaveRequestWorkflowLinks::findCancellation)だけで、
 * workflow_requestsは読まない。
 *
 * - drafted: 取消の申請を開始する(`RequestCompensatoryLeaveCancellation`。承認済み・取消の申請中でない・申請者本人は集約が判定する)。
 * - approved: 取消の申請の承認(`EndCompensatoryLeaveCancellationRequest` outcome=approved。集約が続けて代休を取り消す)。
 * - returned: 差戻し(outcome=returned。代休は承認済みのまま)。
 * - cancelled: 取下げ・代休の取消に伴う自動の取下げ(outcome=cancelled。代休は変えない)。
 *
 * 全てviaReactor=trueで発行し、起点の操作者(initiatedByUserId)をイベントの操作者IDから引き継ぐ。
 */
class CompensatoryLeaveCancellationOnWorkflowRequestReactor extends Reactor
{
    public function __construct(
        private readonly CommandBus $commandBus,
        private readonly LeaveRequestWorkflowLinks $links,
    ) {}

    public function onWorkflowRequestDrafted(WorkflowRequestDrafted $event): void
    {
        if ($event->subjectType !== WorkflowRequestNotificationContent::COMPENSATORY_LEAVE_CANCELLATION
            || $event->subjectId === null
        ) {
            return;
        }

        $this->commandBus->dispatch(new RequestCompensatoryLeaveCancellation(
            compensatoryLeaveRequestId: $event->subjectId,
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

        if ($link === null || $link['leave_kind'] !== LeaveRequestWorkflowLink::KIND_COMPENSATORY) {
            return;
        }

        $this->commandBus->dispatch(new EndCompensatoryLeaveCancellationRequest(
            compensatoryLeaveRequestId: $link['leave_request_id'],
            workflowRequestId: $workflowRequestId,
            outcome: $outcome,
            endedByUserId: $actorUserId,
            isRejection: $isRejection,
            viaReactor: true,
            initiatedByUserId: $actorUserId,
        ));
    }
}
