<?php

namespace App\Domain\SpecialLeave\Events;

use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

/**
 * 特別休暇申請の取消(special_leave.request_cancelled)。末尾の項目は残数側・勤怠側が
 * このイベントだけで消化記録の取消・勤怠の解除を行えるよう集約の状態から記録する(既定値nullは本変更前の保存イベント用)。
 */
class SpecialLeaveRequestCancelled extends ShouldBeStored
{
    public readonly ?string $specialLeaveTypeId;

    public function __construct(
        public readonly string $cancelledByUserId,
        public readonly string $userId,
        public readonly string $targetDate,
        string|int|null $specialLeaveTypeId = null,
        public readonly ?string $leaveType = null,
        public readonly ?float $hours = null,
        public readonly ?float $requestedDays = null,
        public readonly ?string $reason = null,
    ) {
        $this->specialLeaveTypeId = $specialLeaveTypeId === null ? null : (string) $specialLeaveTypeId;
    }
}
