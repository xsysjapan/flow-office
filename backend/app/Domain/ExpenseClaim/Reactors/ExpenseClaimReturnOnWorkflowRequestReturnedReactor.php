<?php

namespace App\Domain\ExpenseClaim\Reactors;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\ExpenseClaim\Commands\ReturnExpenseClaim;
use App\Domain\Workflow\Events\WorkflowRequestRejected;
use App\Domain\Workflow\Events\WorkflowRequestReturned;
use App\Models\ExpenseClaimWorkflowLink;
use Spatie\EventSourcing\EventHandlers\Reactors\Reactor;

/**
 * UC-X011 手順3: workflow_request(subject_type=expense_claim)の差戻しを受けて、
 * 実際のExpenseClaim集約へ`ReturnExpenseClaim`を発行する。
 * 却下(WorkflowRequestRejected)も差戻しと同じ結果にする(changeset 20261224-rejection-final-state)。
 * ワークフローIDから経費精算を特定するのは対応表(expense_claim_workflow_links)だけで、
 * 対応が無い(経費精算の申請でない)場合は何もしない。
 */
class ExpenseClaimReturnOnWorkflowRequestReturnedReactor extends Reactor
{
    public function __construct(private readonly CommandBus $commandBus) {}

    public function onWorkflowRequestReturned(WorkflowRequestReturned $event): void
    {
        $this->returnClaim($event->aggregateRootUuid(), $event->returnedByUserId, $event->comment);
    }

    public function onWorkflowRequestRejected(WorkflowRequestRejected $event): void
    {
        $this->returnClaim($event->aggregateRootUuid(), $event->rejectedByUserId, $event->reason, isRejection: true);
    }

    private function returnClaim(string $workflowRequestId, string $byUserId, string $comment, bool $isRejection = false): void
    {
        $link = ExpenseClaimWorkflowLink::query()->find($workflowRequestId);

        if ($link === null) {
            return;
        }

        $this->commandBus->dispatch(new ReturnExpenseClaim(
            claimId: $link->claim_id,
            returnedByUserId: $byUserId,
            comment: $comment,
            isRejection: $isRejection,
        ));
    }
}
