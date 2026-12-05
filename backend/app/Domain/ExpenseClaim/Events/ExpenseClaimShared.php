<?php

namespace App\Domain\ExpenseClaim\Events;

use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

/**
 * expense_claim.shared (UC-X010)。提出時に明細を含むclaim全体を承認者へ開示したことを表す。
 * ExpenseClaimProjectorの反映処理でentity_sharesへ追記される(App\Models\EntityShare)。
 */
class ExpenseClaimShared extends ShouldBeStored
{
    public function __construct(
        // 承認不要の提出(承認者なし)ではnull。
        public readonly ?string $sharedWithUserId,
        public readonly string $sharedByUserId,
        // 承認不要設定・閾値以下による自動承認の提出か(SubmitExpenseClaimHandlerの$autoApprove)。
        // 過去のイベントには無いため既定値falseで読む。
        public readonly bool $autoApproved = false,
    ) {}
}
