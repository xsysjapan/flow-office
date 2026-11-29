<?php

namespace App\Domain\SpecialLeave\Projectors;

use App\Domain\SpecialLeave\Events\SpecialLeaveGrantRuleCreated;
use App\Models\SpecialLeaveGrantRule;
use App\Models\SpecialLeaveGrantRuleStep;
use Spatie\EventSourcing\EventHandlers\Projectors\Projector;

/**
 * special_leave_grant_rule.* から special_leave_grant_rules と special_leave_grant_rule_steps を作る。
 * 段(steps)は親のイベントが持つ全件を作り直す(段の主キーは連番。rule_id は親の UUID)。
 * 乱数のIDは作らない(ルールのIDは集約ID、段は自動採番)。
 */
class SpecialLeaveGrantRuleProjector extends Projector
{
    public function onSpecialLeaveGrantRuleCreated(SpecialLeaveGrantRuleCreated $event): void
    {
        $ruleId = $event->aggregateRootUuid();

        SpecialLeaveGrantRule::query()->updateOrCreate(
            ['id' => $ruleId],
            [
                'special_leave_type_id' => $event->specialLeaveTypeId,
                'name' => $event->name,
                'work_style_id' => $event->workStyleId,
                'min_attendance_rate' => $event->minAttendanceRate,
                'first_grant_after_months' => $event->firstGrantAfterMonths,
                'grant_cycle_months' => $event->grantCycleMonths,
                'expires_after_months' => $event->expiresAfterMonths,
                'is_active' => $event->isActive,
            ],
        );

        SpecialLeaveGrantRuleStep::query()->where('rule_id', $ruleId)->delete();

        foreach ($event->steps as $step) {
            SpecialLeaveGrantRuleStep::query()->create([
                'rule_id' => $ruleId,
                'continuous_service_months' => $step['continuous_service_months'],
                'grant_days' => $step['grant_days'],
            ]);
        }
    }
}
