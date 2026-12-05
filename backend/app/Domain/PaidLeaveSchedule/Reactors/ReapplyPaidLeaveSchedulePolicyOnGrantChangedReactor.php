<?php

namespace App\Domain\PaidLeaveSchedule\Reactors;

use App\Domain\PaidLeaveSchedule\Events\PaidLeaveGrantPolicyVersionPublished;
use App\Domain\PaidLeaveSchedule\Events\PaidLeaveGrantRuleCreated;
use App\Domain\PaidLeaveSchedule\Events\PaidLeaveGrantRuleDeleted;
use App\Domain\PaidLeaveSchedule\Events\PaidLeaveGrantRuleUpdated;
use App\Domain\PaidLeaveSchedule\Events\PaidLeaveProportionalGrantPolicyVersionPublished;
use App\Jobs\ReapplyPaidLeaveSchedulePolicyJob;
use Spatie\EventSourcing\EventHandlers\Reactors\Reactor;

/**
 * 有給の付与ルール・法定の付与表が変わったとき、対象社員全員の未確定の付与予定を作り直す
 * (`ReapplyPaidLeaveSchedulePolicyJob`を発行する。docs/changesets/20261128-grant-rules-events 論点2)。
 *
 * Controllerからは発行しない(原則17・Reactorに集約)。Jobは`afterCommit()`で、変更のトランザクションが確定した後に積む。
 * 作り直し(replay)では走らない。
 */
class ReapplyPaidLeaveSchedulePolicyOnGrantChangedReactor extends Reactor
{
    public function onPaidLeaveGrantRuleCreated(PaidLeaveGrantRuleCreated $event): void
    {
        ReapplyPaidLeaveSchedulePolicyJob::dispatch("付与ルール「{$event->name}」の作成")->afterCommit();
    }

    public function onPaidLeaveGrantRuleUpdated(PaidLeaveGrantRuleUpdated $event): void
    {
        ReapplyPaidLeaveSchedulePolicyJob::dispatch("付与ルール「{$event->name}」の編集")->afterCommit();
    }

    public function onPaidLeaveGrantRuleDeleted(PaidLeaveGrantRuleDeleted $event): void
    {
        ReapplyPaidLeaveSchedulePolicyJob::dispatch('付与ルールの削除')->afterCommit();
    }

    public function onPaidLeaveGrantPolicyVersionPublished(PaidLeaveGrantPolicyVersionPublished $event): void
    {
        ReapplyPaidLeaveSchedulePolicyJob::dispatch("法定通常付与表({$event->version})の作成")->afterCommit();
    }

    public function onPaidLeaveProportionalGrantPolicyVersionPublished(PaidLeaveProportionalGrantPolicyVersionPublished $event): void
    {
        ReapplyPaidLeaveSchedulePolicyJob::dispatch("法定比例付与表({$event->version})の作成")->afterCommit();
    }
}
