<?php

namespace App\Domain\ExpenseClaim\Commands;

use App\Domain\EventSourcing\Contracts\Command;

/**
 * UC-X011 手順3: 経費精算を差し戻す。
 */
class ReturnExpenseClaim implements Command
{
    public function __construct(
        public readonly string $claimId,
        public readonly string $returnedByUserId,
        public readonly string $comment,
        /** 承認者が却下したことによる差戻しか(既定false=差戻し)。 */
        public readonly bool $isRejection = false,
    ) {}
}
