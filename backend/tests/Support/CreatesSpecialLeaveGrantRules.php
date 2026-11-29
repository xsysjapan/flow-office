<?php

namespace Tests\Support;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\SpecialLeave\Commands\CreateSpecialLeaveGrantRule;
use App\Models\SpecialLeaveGrantRule;

/**
 * 特別休暇の付与ルールの前提データを、CreateSpecialLeaveGrantRule(Command)で作る(テスト用。行を直接書かない)。
 * 省略した項目の既定値は CreateSpecialLeaveGrantRuleHandler が決める。
 * 操作者はシステム(null)として記録する。
 */
trait CreatesSpecialLeaveGrantRules
{
    /**
     * @param  array<string, mixed>  $attributes  special_leave_type_id(必須)・name・work_style_id・min_attendance_rate・
     *                                           first_grant_after_months・grant_cycle_months・expires_after_months・is_active
     * @param  list<array{continuous_service_months: int, grant_days: int}>  $steps
     */
    protected function createSpecialLeaveGrantRule(array $attributes, array $steps = []): SpecialLeaveGrantRule
    {
        return app(CommandBus::class)->dispatch(new CreateSpecialLeaveGrantRule(
            specialLeaveTypeId: (string) $attributes['special_leave_type_id'],
            name: (string) ($attributes['name'] ?? '特別休暇ルール'),
            workStyleId: $attributes['work_style_id'] ?? null,
            minAttendanceRate: $attributes['min_attendance_rate'] ?? null,
            firstGrantAfterMonths: $attributes['first_grant_after_months'] ?? null,
            grantCycleMonths: $attributes['grant_cycle_months'] ?? null,
            expiresAfterMonths: $attributes['expires_after_months'] ?? null,
            isActive: $attributes['is_active'] ?? null,
            steps: $steps,
            actorUserId: null,
        ));
    }
}
