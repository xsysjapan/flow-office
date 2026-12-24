<?php

namespace App\Domain\SpecialLeave\Commands;

use App\Domain\EventSourcing\Contracts\Command;

/**
 * 承認済みの特別休暇の取消の申請を終わらせる。outcomeは
 * approved(取消の申請の承認。特別休暇を取り消す)・returned(差戻し)・cancelled(取下げ。特別休暇の取消に伴う自動の取下げを含む)。
 *
 * 取消の申請のワークフローの承認・差戻し・取消(workflow_request.approved/returned/cancelled)を受けた
 * 特別休暇の文脈のReactorが発行する(viaReactor=true)。その取消の申請が申請中でなければ何もしない(冪等)。
 */
class EndSpecialLeaveCancellationRequest implements Command
{
    public function __construct(
        public readonly string $specialLeaveRequestId,
        public readonly string $workflowRequestId,
        public readonly string $outcome,
        public readonly ?string $endedByUserId,
        public readonly bool $viaReactor = false,
        public readonly ?string $initiatedByUserId = null,
        /** 承認者が却下したことによる差戻しか(既定false=差戻し)。 */
        public readonly bool $isRejection = false,
    ) {}
}
