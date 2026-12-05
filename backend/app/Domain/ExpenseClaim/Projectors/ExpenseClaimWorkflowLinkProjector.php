<?php

namespace App\Domain\ExpenseClaim\Projectors;

use App\Domain\Workflow\Events\WorkflowRequestDrafted;
use App\Domain\Workflow\Support\WorkflowRequestNotificationContent;
use App\Models\ExpenseClaimWorkflowLink;
use Spatie\EventSourcing\EventHandlers\Projectors\Projector;

/**
 * ワークフローID→経費精算の対応表(expense_claim_workflow_links)を作る。
 *
 * - workflow_request.drafted(subjectType=expense_claim): ワークフローID(集約ID)と経費精算ID(subjectId)を対応付ける。
 *
 * 経費精算文脈のReactorは、ワークフローの承認・差戻し・取消をこの表だけで経費精算に結び付ける
 * (workflow_requestsを読まない)。workflow_request_idをキーにupdateOrCreateするため冪等。
 * 再生成は表を空にしてから event-sourcing:replay ExpenseClaimWorkflowLinkProjector で行う。
 */
class ExpenseClaimWorkflowLinkProjector extends Projector
{
    public function onWorkflowRequestDrafted(WorkflowRequestDrafted $event): void
    {
        if ($event->subjectType !== WorkflowRequestNotificationContent::EXPENSE_CLAIM || $event->subjectId === null) {
            return;
        }

        ExpenseClaimWorkflowLink::query()->updateOrCreate(
            ['workflow_request_id' => $event->aggregateRootUuid()],
            ['claim_id' => $event->subjectId, 'stored_event_id' => $event->storedEventId()],
        );
    }
}
