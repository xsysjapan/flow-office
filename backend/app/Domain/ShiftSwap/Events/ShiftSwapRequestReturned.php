<?php

namespace App\Domain\ShiftSwap\Events;

use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

class ShiftSwapRequestReturned extends ShouldBeStored
{
    public function __construct(
        public readonly string $returnedByUserId,
        public readonly string $comment,
        /** 承認者が却下したことによる差戻しか(既定false=差戻し。旧イベントは差戻し)。 */
        public readonly bool $isRejection = false,
    ) {}
}
