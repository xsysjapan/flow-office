<?php

namespace App\Domain\ExpenseClaim\Reactors;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\ExpenseClaim\Commands\ReturnExpenseClaim;
use App\Domain\Workflow\Events\WorkflowRequestReturned;
use App\Models\ExpenseClaimWorkflowLink;
use Spatie\EventSourcing\EventHandlers\Reactors\Reactor;

/**
 * UC-X011 手順3: workflow_request(subject_type=expense_claim)の差戻しを受けて、
 * 実際のExpenseClaim集約へ`ReturnExpenseClaim`を発行する。
 * ワークフローIDから経費精算を特定するのは対応表(expense_claim_workflow_links)だけで、
 * 対応が無い(経費精算の申請でない)場合は何もしない。
 */
class ExpenseClaimReturnOnWorkflowRequestReturnedReactor extends Reactor
{
    public function __construct(private readonly CommandBus $commandBus) {}

    public function onWorkflowRequestReturned(WorkflowRequestReturned $event): void
    {
        $link = ExpenseClaimWorkflowLink::query()->find($event->aggregateRootUuid());

        if ($link === null) {
            return;
        }

        $this->commandBus->dispatch(new ReturnExpenseClaim(
            claimId: $link->claim_id,
            returnedByUserId: $event->returnedByUserId,
            comment: $event->comment,
        ));
    }
}
