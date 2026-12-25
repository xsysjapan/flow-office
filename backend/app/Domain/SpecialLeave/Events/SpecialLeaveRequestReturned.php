<?php

namespace App\Domain\SpecialLeave\Events;

use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

/**
 * 特別休暇申請の差戻し(special_leave.request_returned)。末尾の項目は残数側・勤怠側が
 * このイベントだけで消化記録の取消・勤怠の解除を行えるよう集約の状態から記録する(既定値nullは本変更前の保存イベント用)。
 */
class SpecialLeaveRequestReturned extends ShouldBeStored
{
    public readonly ?string $specialLeaveTypeId;

    public function __construct(
        public readonly string $returnedByUserId,
        public readonly string $comment,
        public readonly string $userId,
        public readonly string $targetDate,
        string|int|null $specialLeaveTypeId = null,
        public readonly ?string $leaveType = null,
        public readonly ?float $hours = null,
        public readonly ?float $requestedDays = null,
        /** 承認者が却下したことによる差戻しか(既定false=差戻し。旧イベントは差戻し)。 */
        public readonly bool $isRejection = false,
    ) {
        $this->specialLeaveTypeId = $specialLeaveTypeId === null ? null : (string) $specialLeaveTypeId;
    }
}
