<?php

namespace App\Domain\ShiftSwap\Commands;

use App\Domain\EventSourcing\Contracts\Command;

class ReturnShiftSwapRequest implements Command
{
    public function __construct(
        public readonly string $shiftSwapRequestId,
        public readonly string $returnedByUserId,
        public readonly string $comment,
        /** 承認者が却下したことによる差戻しか(既定false=差戻し)。 */
        public readonly bool $isRejection = false,
    ) {}
}
