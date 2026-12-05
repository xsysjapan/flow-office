<?php

namespace App\Domain\PaidLeave\Commands;

use App\Domain\EventSourcing\Contracts\Command;

/**
 * 承認済みの有給の取消の申請を開始する(有給申請の集約へ記録する)。
 *
 * 取消の申請のワークフローの下書き(workflow_request.drafted。subject_type=paid_leave_cancellation)を受けた
 * 有給の文脈のReactorだけが発行する(viaReactor=true)。同じワークフローの取消の申請が既に開始済みなら何もしない(冪等)。
 * paidLeaveRequestIdは元の有給申請のID(ワークフローのsubject_id)。
 */
class RequestPaidLeaveCancellation implements Command
{
    public function __construct(
        public readonly string $paidLeaveRequestId,
        public readonly string $requestedByUserId,
        public readonly string $workflowRequestId,
        public readonly ?string $approverUserId,
        public readonly ?string $reason,
        public readonly bool $viaReactor = false,
        public readonly ?string $initiatedByUserId = null,
    ) {}
}
