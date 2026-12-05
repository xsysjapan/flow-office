<?php

namespace App\Domain\PaidLeaveSchedule\Projectors;

use App\Domain\PaidLeaveSchedule\Events\PaidLeaveGrantRuleCreated;
use App\Domain\PaidLeaveSchedule\Events\PaidLeaveGrantRuleDeleted;
use App\Domain\PaidLeaveSchedule\Events\PaidLeaveGrantRuleUpdated;
use App\Models\PaidLeaveGrantRule;
use App\Models\PaidLeaveGrantRuleStep;
use Spatie\EventSourcing\EventHandlers\Projectors\Projector;

/**
 * 有給の付与ルール(`paid_leave_grant_rules`)と段(`paid_leave_grant_rule_steps`)を、ルールのイベントから作る。
 *
 * 段は親のイベントの全件から作り直す(段の主キーは連番。`rule_id`は親のUUID)。作成日時・更新日時はイベントの発生時刻。
 * 削除では段を先に消す(作り直しの間は外部キーの連鎖が働かないため、子を明示的に消す)。
 */
class PaidLeaveGrantRuleProjector extends Projector
{
    public function onPaidLeaveGrantRuleCreated(PaidLeaveGrantRuleCreated $event): void
    {
        $this->upsert($event);
    }

    public function onPaidLeaveGrantRuleUpdated(PaidLeaveGrantRuleUpdated $event): void
    {
        $this->upsert($event);
    }

    public function onPaidLeaveGrantRuleDeleted(PaidLeaveGrantRuleDeleted $event): void
    {
        PaidLeaveGrantRuleStep::query()->where('rule_id', $event->ruleId)->delete();
        PaidLeaveGrantRule::query()->whereKey($event->ruleId)->delete();
    }

    private function upsert(PaidLeaveGrantRuleCreated|PaidLeaveGrantRuleUpdated $event): void
    {
        $at = $event->createdAt();

        $rule = PaidLeaveGrantRule::query()->find($event->ruleId) ?? new PaidLeaveGrantRule;
        $rule->id = $event->ruleId;
        $rule->fill([
            'name' => $event->name,
            'work_style_id' => $event->workStyleId,
            'min_attendance_rate' => $event->minAttendanceRate,
            'first_grant_after_months' => $event->firstGrantAfterMonths,
            'grant_cycle_months' => $event->grantCycleMonths,
            'grant_cycle_type' => $event->grantCycleType,
            'is_active' => $event->isActive,
        ]);

        if (! $rule->exists) {
            $rule->created_at = $at;
        }
        $rule->updated_at = $at;
        $rule->save();

        PaidLeaveGrantRuleStep::query()->where('rule_id', $event->ruleId)->delete();

        foreach ($event->steps as $step) {
            $row = new PaidLeaveGrantRuleStep([
                'rule_id' => $event->ruleId,
                'grant_category' => $step['grant_category'],
                'continuous_service_months' => $step['continuous_service_months'],
                'grant_days' => $step['grant_days'],
            ]);
            $row->created_at = $at;
            $row->updated_at = $at;
            $row->save();
        }
    }
}
