<?php

namespace App\Domain\SpecialLeave\Commands;

use App\Domain\EventSourcing\Contracts\Command;

/**
 * 承認済みの特別休暇の取消の申請を開始する(特別休暇申請の集約へ記録する)。
 *
 * 取消の申請のワークフローの下書き(workflow_request.drafted。subject_type=special_leave_cancellation)を受けた
 * 特別休暇の文脈のReactorだけが発行する(viaReactor=true)。同じワークフローの取消の申請が既に開始済みなら何もしない(冪等)。
 * specialLeaveRequestIdは元の特別休暇申請のID(ワークフローのsubject_id)。
 */
class RequestSpecialLeaveCancellation implements Command
{
    public function __construct(
        public readonly string $specialLeaveRequestId,
        public readonly string $requestedByUserId,
        public readonly string $workflowRequestId,
        public readonly ?string $approverUserId,
        public readonly ?string $reason,
        public readonly bool $viaReactor = false,
        public readonly ?string $initiatedByUserId = null,
    ) {}
}
