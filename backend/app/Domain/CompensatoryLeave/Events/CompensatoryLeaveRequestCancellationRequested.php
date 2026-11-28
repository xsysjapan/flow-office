<?php

namespace App\Domain\CompensatoryLeave\Events;

use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

/**
 * 承認済みの代休の取消の申請の開始(compensatory_leave.cancellation_requested)。workflowRequestIdは取消の申請の
 * ワークフロー(subject_type=compensatory_leave_cancellation。subject_idは元の代休申請ID=集約ID)。
 * userIdは申請者。取消の申請が終わる(承認・差戻し・取下げ)まで、同じ申請に2つ目の取消の申請は出せない。
 */
class CompensatoryLeaveRequestCancellationRequested extends ShouldBeStored
{
    public function __construct(
        public readonly string $userId,
        public readonly string $workflowRequestId,
        public readonly ?string $approverUserId,
        public readonly ?string $reason,
    ) {}
}
