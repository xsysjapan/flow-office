<?php

namespace App\Domain\SpecialLeave\Events;

use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

/**
 * 承認済みの特別休暇の取消の申請の開始(special_leave.cancellation_requested)。workflowRequestIdは取消の申請の
 * ワークフロー(subject_type=special_leave_cancellation。subject_idは元の特別休暇申請ID=集約ID)。
 * userIdは申請者。取消の申請が終わる(承認・差戻し・取下げ)まで、同じ申請に2つ目の取消の申請は出せない。
 */
class SpecialLeaveRequestCancellationRequested extends ShouldBeStored
{
    public function __construct(
        public readonly string $userId,
        public readonly string $workflowRequestId,
        public readonly ?string $approverUserId,
        public readonly ?string $reason,
    ) {}
}
