<?php

namespace App\Domain\Workflow\Reactors;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\CompensatoryLeave\Events\CompensatoryLeaveRequestCancellationRequested;
use App\Domain\Workflow\Commands\SubmitWorkflowRequest;
use App\Models\WorkflowRequest;
use App\Models\WorkflowRequestStatus;
use Spatie\EventSourcing\EventHandlers\Reactors\Reactor;

/**
 * 承認済みの代休の取消の申請の開始(`compensatory_leave.cancellation_requested`)を受けて、起点となった下書きの
 * workflow_request(subject_type=compensatory_leave_cancellation)を提出済みにする。承認依頼通知(承認者が申請者本人なら
 * その場の承認)は SubmitWorkflowRequestHandler が行う。代休の申請の *.shared を受ける同種のReactorと同じ形。
 */
class SubmitWorkflowRequestOnCompensatoryLeaveCancellationRequestedReactor extends Reactor
{
    public function __construct(private readonly CommandBus $commandBus) {}

    public function onCompensatoryLeaveRequestCancellationRequested(CompensatoryLeaveRequestCancellationRequested $event): void
    {
        $workflowRequest = WorkflowRequest::query()
            ->where('id', $event->workflowRequestId)
            ->where('status', WorkflowRequestStatus::DRAFT)
            ->first();

        if ($workflowRequest === null) {
            return;
        }

        $this->commandBus->dispatch(new SubmitWorkflowRequest(
            workflowRequestId: $workflowRequest->id,
            submittedByUserId: $workflowRequest->applicant_user_id,
            approverUserId: $workflowRequest->approver_user_id,
            viaReactor: true,
            initiatedByUserId: $workflowRequest->applicant_user_id,
        ));
    }
}
