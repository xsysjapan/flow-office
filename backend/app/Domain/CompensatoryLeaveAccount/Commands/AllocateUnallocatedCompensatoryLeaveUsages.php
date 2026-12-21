<?php

namespace App\Domain\CompensatoryLeaveAccount\Commands;

use App\Domain\EventSourcing\Contracts\Command;

/**
 * 付与が確定した後の、未充当の消化記録の再計画(口座単位)。承認済みで未充当が残る消化記録を、
 * その時点の確定済み付与へ利用日の昇順で充当する(仕様 決定2・3)。
 *
 * 付与の確定(`CompensatoryLeaveAccountGrantConfirmed`)を購読するReactorが`viaReactor=true`で発行する。
 * 充当できるものが無ければ何もしない(冪等)。運用コマンドからは`viaReactor=false`で発行する。
 */
class AllocateUnallocatedCompensatoryLeaveUsages implements Command
{
    public function __construct(
        public readonly string $userId,
        public readonly bool $viaReactor = false,
        public readonly ?string $initiatedByUserId = null,
    ) {}
}
