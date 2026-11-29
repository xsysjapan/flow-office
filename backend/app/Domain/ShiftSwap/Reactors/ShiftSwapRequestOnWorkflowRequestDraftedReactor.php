<?php

namespace App\Domain\ShiftSwap\Reactors;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\ShiftSwap\Commands\RequestShiftSwap;
use App\Domain\Workflow\Events\WorkflowRequestDrafted;
use App\Domain\Workflow\Support\WorkflowRequestNotificationContent;
use Spatie\EventSourcing\EventHandlers\Reactors\Reactor;

/**
 * 振替休日申請は`DraftWorkflowRequest`(subject_type=shift_swap_request)を起点とし、
 * このReactorが実際のShiftSwapRequest集約へ`RequestShiftSwap`を発行する
 * (ルートCLAUDE.md「操作経路と業務ロジックを分離する」)。
 *
 * 申請の内容(申請者・承認者・振替休日申請ID・form_data)は`WorkflowRequestDrafted`のpayloadから取る
 * (workflow_requestsは読まない)。
 *
 * ShiftSwapRequest側の結果(`ShiftSwapRequestShared`)を
 * SubmitWorkflowRequestOnShiftSwapRequestSharedReactor が受け、workflow_requestを提出済みにする。
 */
class ShiftSwapRequestOnWorkflowRequestDraftedReactor extends Reactor
{
    public function __construct(private readonly CommandBus $commandBus) {}

    public function onWorkflowRequestDrafted(WorkflowRequestDrafted $event): void
    {
        if ($event->subjectType !== WorkflowRequestNotificationContent::SHIFT_SWAP_REQUEST || $event->approverUserId === null) {
            return;
        }

        $formData = $event->formData;

        $this->commandBus->dispatch(new RequestShiftSwap(
            userId: $event->applicantUserId,
            targetDate: $formData['target_date'] ?? '',
            substituteDate: $formData['substitute_date'] ?? '',
            approverUserId: $event->approverUserId,
            reason: $formData['reason'] ?? null,
            workflowRequestId: $event->aggregateRootUuid(),
            requestId: $event->subjectId,
        ));
    }
}
