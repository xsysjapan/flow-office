<?php

namespace App\Domain\ShiftSwap\Reactors;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\ShiftSwap\Commands\ApproveShiftSwapRequest;
use App\Domain\Workflow\Events\WorkflowRequestApproved;
use App\Models\ShiftSwapWorkflowLink;
use Spatie\EventSourcing\EventHandlers\Reactors\Reactor;

/**
 * workflow_request(subject_type=shift_swap_request)の承認を受けて、実際の
 * ShiftSwapRequest集約へ`ApproveShiftSwapRequest`を発行する。
 * ワークフローIDから振替休日申請を特定するのは対応表(shift_swap_workflow_links)だけで、
 * 対応が無い(振替休日の申請でない)場合は何もしない。
 */
class ShiftSwapApprovalOnWorkflowRequestApprovedReactor extends Reactor
{
    public function __construct(private readonly CommandBus $commandBus) {}

    public function onWorkflowRequestApproved(WorkflowRequestApproved $event): void
    {
        $link = ShiftSwapWorkflowLink::query()->find($event->aggregateRootUuid());

        if ($link === null) {
            return;
        }

        $this->commandBus->dispatch(new ApproveShiftSwapRequest(
            shiftSwapRequestId: $link->shift_swap_request_id,
            approvedByUserId: $event->approvedByUserId,
        ));
    }
}
