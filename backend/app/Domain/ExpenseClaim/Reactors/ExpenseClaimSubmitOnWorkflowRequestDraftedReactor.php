<?php

namespace App\Domain\ExpenseClaim\Reactors;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\ExpenseClaim\Commands\SubmitExpenseClaim;
use App\Domain\Workflow\Events\WorkflowRequestDrafted;
use App\Domain\Workflow\Support\WorkflowRequestNotificationContent;
use Spatie\EventSourcing\EventHandlers\Reactors\Reactor;

/**
 * UC-X010: 経費精算の提出は`DraftWorkflowRequest`(subject_type=expense_claim)を起点とし、
 * このReactorが実際のExpenseClaim集約へ`SubmitExpenseClaim`を発行する
 * (ルートCLAUDE.md「操作経路と業務ロジックを分離する」)。
 *
 * 申請の内容(経費精算ID・申請者・承認者)は`WorkflowRequestDrafted`のpayloadから取る
 * (workflow_requestsは読まない。対応表もこの時点では未作成のため使わない)。
 *
 * ExpenseClaim側の提出結果(`ExpenseClaimShared`)を
 * SubmitWorkflowRequestOnExpenseClaimSharedReactor が受け、workflow_requestを提出済みにする。
 */
class ExpenseClaimSubmitOnWorkflowRequestDraftedReactor extends Reactor
{
    public function __construct(private readonly CommandBus $commandBus) {}

    public function onWorkflowRequestDrafted(WorkflowRequestDrafted $event): void
    {
        if ($event->subjectType !== WorkflowRequestNotificationContent::EXPENSE_CLAIM
            || $event->subjectId === null
            || $event->approverUserId === null) {
            return;
        }

        $this->commandBus->dispatch(new SubmitExpenseClaim(
            claimId: $event->subjectId,
            approverUserId: $event->approverUserId,
            submittedByUserId: $event->applicantUserId,
        ));
    }
}
