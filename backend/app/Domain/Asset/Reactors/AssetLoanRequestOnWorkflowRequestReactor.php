<?php

namespace App\Domain\Asset\Reactors;

use App\Domain\Workflow\Events\WorkflowRequestApproved;
use App\Domain\Workflow\Events\WorkflowRequestCancelled;
use App\Domain\Workflow\Events\WorkflowRequestRejected;
use App\Domain\Workflow\Events\WorkflowRequestReturned;
use App\Domain\Workflow\Events\WorkflowRequestSubmitted;
use App\Models\AssetLoanRequest;
use App\Models\AssetLoanRequestStatus;
use App\Models\AssetLoanWorkflowLink;
use Spatie\EventSourcing\EventHandlers\Reactors\Reactor;

/**
 * 貸出申請(request_types.code=asset_loan)の workflow_requests側イベントを購読し、
 * asset_loan_requests(読み取り専用Projection)を更新する(spec 論点2)。
 * 備品ドメイン独自の申請イベントは持たない。行の新規作成は提出時(submitted)に行う
 * (下書きの段階では「申請」として扱わない)。
 *
 * 提出のときは、備品の対応表(asset_loan_workflow_links。下書きの時点で作られる)だけを読む。
 * workflow_requests・request_types は読まない(原則15)。
 */
class AssetLoanRequestOnWorkflowRequestReactor extends Reactor
{
    public function onWorkflowRequestSubmitted(WorkflowRequestSubmitted $event): void
    {
        // 貸出申請でない・資産IDが無い申請は対応表が無い(何もしない)。
        $link = AssetLoanWorkflowLink::query()->find($event->aggregateRootUuid());
        if ($link === null) {
            return;
        }

        AssetLoanRequest::query()->updateOrCreate(
            ['id' => $event->aggregateRootUuid()],
            [
                'asset_id' => $link->asset_id,
                'applicant_user_id' => $link->applicant_user_id,
                'approver_user_id' => $event->approverUserId,
                'status' => AssetLoanRequestStatus::PENDING,
                'purpose' => $link->purpose,
                'submitted_at' => $event->createdAt(),
            ],
        );
    }

    public function onWorkflowRequestApproved(WorkflowRequestApproved $event): void
    {
        $loanRequest = AssetLoanRequest::query()->find($event->aggregateRootUuid());
        if ($loanRequest === null) {
            return;
        }

        $loanRequest->update([
            'status' => AssetLoanRequestStatus::APPROVED,
            'approved_at' => $event->createdAt(),
        ]);
    }

    public function onWorkflowRequestRejected(WorkflowRequestRejected $event): void
    {
        $loanRequest = AssetLoanRequest::query()->find($event->aggregateRootUuid());
        if ($loanRequest === null) {
            return;
        }

        $loanRequest->update([
            'status' => AssetLoanRequestStatus::REJECTED,
            'rejected_at' => $event->createdAt(),
            'rejection_reason' => $event->reason,
        ]);
    }

    /**
     * 差戻しで貸出の申請も終える(pending→returned。差戻しは最終の結果で、同じワークフローは提出し直せない)。
     * 既に差し戻された行(この処理の導入前)は補正しない。
     */
    public function onWorkflowRequestReturned(WorkflowRequestReturned $event): void
    {
        $loanRequest = AssetLoanRequest::query()->find($event->aggregateRootUuid());
        if ($loanRequest === null || $loanRequest->status !== AssetLoanRequestStatus::PENDING) {
            return;
        }

        $loanRequest->update(['status' => AssetLoanRequestStatus::RETURNED]);
    }

    /**
     * pending→withdrawn(承認前に申請者が取消)、approved→cancelled(承認済み取消)を
     * 取消前のstatusから判定する(spec「状態遷移」)。
     */
    public function onWorkflowRequestCancelled(WorkflowRequestCancelled $event): void
    {
        $loanRequest = AssetLoanRequest::query()->find($event->aggregateRootUuid());
        if ($loanRequest === null) {
            return;
        }

        if ($loanRequest->status === AssetLoanRequestStatus::PENDING) {
            $loanRequest->update([
                'status' => AssetLoanRequestStatus::WITHDRAWN,
                'withdrawn_at' => $event->createdAt(),
            ]);

            return;
        }

        if ($loanRequest->status === AssetLoanRequestStatus::APPROVED) {
            $loanRequest->update([
                'status' => AssetLoanRequestStatus::CANCELLED,
                'cancelled_at' => $event->createdAt(),
            ]);
        }
    }
}
