<?php

namespace App\Domain\PaidLeaveSchedule\Handlers;

use App\Domain\EventSourcing\Contracts\Command;
use App\Domain\EventSourcing\Contracts\CommandHandler;
use App\Domain\PaidLeaveSchedule\Aggregates\PaidLeaveGrantRuleAggregate;
use App\Domain\PaidLeaveSchedule\Commands\DeletePaidLeaveGrantRule;

/**
 * 無効な有給の付与ルールを削除する。有効なルールの削除は集約が拒否する(DomainRuleException・422)。
 *
 * @implements CommandHandler<DeletePaidLeaveGrantRule>
 */
class DeletePaidLeaveGrantRuleHandler implements CommandHandler
{
    public function handle(Command $command): mixed
    {
        assert($command instanceof DeletePaidLeaveGrantRule);

        PaidLeaveGrantRuleAggregate::retrieve($command->ruleId)
            ->delete()
            ->persist();

        return null;
    }
}
