<?php

namespace App\Domain\CompensatoryLeave\Commands;

use App\Domain\EventSourcing\Contracts\Command;

/**
 * 承認済みの代休の取消の申請を開始する(代休申請の集約へ記録する)。
 *
 * 取消の申請のワークフローの下書き(workflow_request.drafted。subject_type=compensatory_leave_cancellation)を受けた
 * 代休の文脈のReactorだけが発行する(viaReactor=true)。同じワークフローの取消の申請が既に開始済みなら何もしない(冪等)。
 * compensatoryLeaveRequestIdは元の代休申請のID(ワークフローのsubject_id)。
 */
class RequestCompensatoryLeaveCancellation implements Command
{
    public function __construct(
        public readonly string $compensatoryLeaveRequestId,
        public readonly string $requestedByUserId,
        public readonly string $workflowRequestId,
        public readonly ?string $approverUserId,
        public readonly ?string $reason,
        public readonly bool $viaReactor = false,
        public readonly ?string $initiatedByUserId = null,
    ) {}
}
