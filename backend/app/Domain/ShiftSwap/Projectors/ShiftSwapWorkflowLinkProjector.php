<?php

namespace App\Domain\ShiftSwap\Projectors;

use App\Domain\Workflow\Events\WorkflowRequestDrafted;
use App\Domain\Workflow\Support\WorkflowRequestNotificationContent;
use App\Models\ShiftSwapWorkflowLink;
use Spatie\EventSourcing\EventHandlers\Projectors\Projector;

/**
 * ワークフローID→振替休日申請の対応表(shift_swap_workflow_links)を作る。
 *
 * - workflow_request.drafted(subjectType=shift_swap_request): ワークフローID(集約ID)と振替休日申請ID(subjectId)を対応付ける。
 *
 * 振替休日文脈のReactorは、ワークフローの承認・差戻し・取消をこの表だけで振替休日申請に結び付ける
 * (workflow_requestsを読まない)。workflow_request_idをキーにupdateOrCreateするため冪等。
 * 再生成は表を空にしてから event-sourcing:replay ShiftSwapWorkflowLinkProjector で行う。
 */
class ShiftSwapWorkflowLinkProjector extends Projector
{
    public function onWorkflowRequestDrafted(WorkflowRequestDrafted $event): void
    {
        if ($event->subjectType !== WorkflowRequestNotificationContent::SHIFT_SWAP_REQUEST || $event->subjectId === null) {
            return;
        }

        ShiftSwapWorkflowLink::query()->updateOrCreate(
            ['workflow_request_id' => $event->aggregateRootUuid()],
            ['shift_swap_request_id' => $event->subjectId],
        );
    }
}
