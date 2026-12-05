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
 * 作成日時・更新日時はイベントの発生時刻(作り直しで同じ値になる。有給の付与ルールと同じ。変更セット 20261128-grant-rules-events 論点3b)。
 */
class SpecialLeaveGrantRuleProjector extends Projector
{
    public function onSpecialLeaveGrantRuleCreated(SpecialLeaveGrantRuleCreated $event): void
    {
        $ruleId = $event->aggregateRootUuid();
        $at = $event->createdAt();

        // 作成日時は fillable に含めない(fill では入らないため、直接代入する)。
        $rule = SpecialLeaveGrantRule::query()->find($ruleId) ?? new SpecialLeaveGrantRule;
        $rule->id = $ruleId;
        $rule->fill([
            'special_leave_type_id' => $event->specialLeaveTypeId,
            'name' => $event->name,
            'work_style_id' => $event->workStyleId,
            'min_attendance_rate' => $event->minAttendanceRate,
            'first_grant_after_months' => $event->firstGrantAfterMonths,
            'grant_cycle_months' => $event->grantCycleMonths,
            'expires_after_months' => $event->expiresAfterMonths,
            'is_active' => $event->isActive,
        ]);
        if (! $rule->exists) {
            $rule->created_at = $at;
        }
        $rule->updated_at = $at;
        $rule->save();

        SpecialLeaveGrantRuleStep::query()->where('rule_id', $ruleId)->delete();

        foreach ($event->steps as $step) {
            $row = new SpecialLeaveGrantRuleStep([
                'rule_id' => $ruleId,
                'continuous_service_months' => $step['continuous_service_months'],
                'grant_days' => $step['grant_days'],
            ]);
            $row->created_at = $at;
            $row->updated_at = $at;
            $row->save();
        }
    }
}
