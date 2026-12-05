<?php

namespace App\Domain\PaidLeaveRequest\Events;

use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

/**
 * 有給申請の申請(paid_leave_request.requested)。本変更以後に新規作成された申請のみ記録する。
 *
 * 日は`dates`(昇順のY-m-d。期間・複数日の申請)。旧イベントは`dates`が無く`targetDate`(1日)だけを持つため、
 * どちらも既定値付きで持ち、`days()`で日の一覧を返す(旧イベントは[targetDate])。購読側は`days()`だけを使う。
 */
class PaidLeaveRequestLifecycleRequested extends ShouldBeStored
{
    /**
     * @param  list<string>  $dates
     */
    public function __construct(
        public readonly string $userId,
        public readonly string $leaveType,
        public readonly ?float $hours,
        public readonly float $requestedDays,
        public readonly ?string $approverUserId,
        public readonly ?string $reason,
        public readonly ?string $requestGroupId = null,
        public readonly ?string $workflowRequestId = null,
        public readonly ?string $targetDate = null,
        public readonly array $dates = [],
    ) {}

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
