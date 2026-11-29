<?php

namespace App\Domain\SpecialLeave\Events;

use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

/**
 * 特別休暇申請の申請(special_leave.requested)。
 *
 * 日は`dates`(昇順のY-m-d。期間・複数日の申請)。旧イベントは`dates`が無く`targetDate`(1日)だけを持つため、
 * どちらも既定値付きで持ち、`days()`で日の一覧を返す(旧イベントは[targetDate])。購読側は`days()`だけを使う。
 */
class SpecialLeaveRequested extends ShouldBeStored
{
    public readonly string $specialLeaveTypeId;

    /**
     * @param  list<string>  $dates
     */
    public function __construct(
        public readonly string $userId,
        string|int $specialLeaveTypeId,
        public readonly string $leaveType,
        public readonly ?float $hours,
        public readonly float $requestedDays,
        public readonly string $approverUserId,
        public readonly ?string $reason,
        public readonly ?string $requestGroupId = null,
        public readonly ?string $targetDate = null,
        public readonly array $dates = [],
    ) {
        $this->specialLeaveTypeId = (string) $specialLeaveTypeId;
    }

    /**
     * 申請の日の一覧(昇順)。
     *
     * @return list<string>
     */
    public function days(): array
    {
        if ($this->dates !== []) {
            return array_values($this->dates);
        }

        return $this->targetDate === null ? [] : [$this->targetDate];
    }
}
