<?php

namespace App\Domain\ExpenseClaim\Events;

use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

/**
 * expense_claim.submitted (UC-X010)。
 */
class ExpenseClaimSubmitted extends ShouldBeStored
{
    public function __construct(
        public readonly string $submittedByUserId,
        // 承認不要の提出ではnull。過去のイベントは値を持つ。
        public readonly ?string $approverUserId = null,
    ) {}
}
