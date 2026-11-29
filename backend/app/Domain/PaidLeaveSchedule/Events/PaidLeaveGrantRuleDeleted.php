<?php

namespace App\Domain\PaidLeaveSchedule\Events;

use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

/**
 * paid_leave_grant_rule.deleted
 *
 * 無効な有給の付与ルールを削除した(有効なルールは削除できない)。段も読み取りビューから消える。
 */
class PaidLeaveGrantRuleDeleted extends ShouldBeStored
{
    public function __construct(
        public readonly string $ruleId,
    ) {}
}
