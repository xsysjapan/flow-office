<?php

namespace App\Domain\ShiftSwap\Reactors;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\ShiftSwap\Commands\ReturnShiftSwapRequest;
use App\Domain\Workflow\Events\WorkflowRequestReturned;
use App\Models\ShiftSwapWorkflowLink;
use Spatie\EventSourcing\EventHandlers\Reactors\Reactor;

/**
 * workflow_request(subject_type=shift_swap_request)の差戻しを受けて、実際の
 * ShiftSwapRequest集約へ`ReturnShiftSwapRequest`を発行する。
 * ワークフローIDから振替休日申請を特定するのは対応表(shift_swap_workflow_links)だけで、
 * 対応が無い(振替休日の申請でない)場合は何もしない。
 */
class ShiftSwapReturnOnWorkflowRequestReturnedReactor extends Reactor
{
    public function __construct(private readonly CommandBus $commandBus) {}

    public function onWorkflowRequestReturned(WorkflowRequestReturned $event): void
    {
        $link = ShiftSwapWorkflowLink::query()->find($event->aggregateRootUuid());

        if ($link === null) {
            return;
        }

        $this->commandBus->dispatch(new ReturnShiftSwapRequest(
            shiftSwapRequestId: $link->shift_swap_request_id,
            returnedByUserId: $event->returnedByUserId,
            comment: $event->comment,
        ));
    }
}
