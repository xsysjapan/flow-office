<?php

namespace App\Domain\PaidLeaveSchedule\Commands;

use App\Domain\EventSourcing\Contracts\Command;

/**
 * 有給の付与ルールを削除する。有効なルールは削除できない(先に無効化する。集約が判定する)。
 */
class DeletePaidLeaveGrantRule implements Command
{
    public function __construct(
        public readonly string $ruleId,
    ) {}
}
