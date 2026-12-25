<?php

namespace App\Domain\CompensatoryLeave\Events;

use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

/**
 * 承認済みの代休の取消の申請の終わり(compensatory_leave.cancellation_ended)。outcomeは
 * approved(承認。続けて代休の取消を記録する)・returned(差戻し)・cancelled(取下げ・休暇の取消による自動の取下げ)。
 * returned・cancelledでは代休の申請の状態は変わらない(承認済みのまま)。endedByUserIdは承認者・差戻した人・取り下げた人。
 */
class CompensatoryLeaveRequestCancellationEnded extends ShouldBeStored
{
    public function __construct(
        public readonly string $userId,
        public readonly string $workflowRequestId,
        public readonly string $outcome,
        public readonly ?string $endedByUserId,
        /** 承認者が却下したことによる差戻しか(既定false=差戻し。旧イベントは差戻し)。 */
        public readonly bool $isRejection = false,
    ) {}
}
