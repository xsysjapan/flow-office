<?php

namespace App\Domain\PaidLeaveSchedule\Projectors;

use App\Domain\PaidLeaveSchedule\Events\PaidLeaveGrantPolicyVersionPublished;
use App\Domain\PaidLeaveSchedule\Events\PaidLeaveProportionalGrantPolicyVersionPublished;
use App\Models\PaidLeaveGrantPolicy;
use App\Models\PaidLeaveProportionalGrantPolicy;
use Spatie\EventSourcing\EventHandlers\Projectors\Projector;

/**
 * 法定の付与表(通常 `paid_leave_grant_policies`・比例 `paid_leave_proportional_grant_policies`)を、版の公開のイベントから作る。
 * 版は追記のみ(既存の版を書き換えない)。同じ版の行は作り直しても重複しない(版ごとに消してから書く)。
 * 行の作成日時・更新日時はイベントの発生時刻。
 */
class PaidLeaveGrantPolicyProjector extends Projector
{
    public function onPaidLeaveGrantPolicyVersionPublished(PaidLeaveGrantPolicyVersionPublished $event): void
    {
        // 冪等: 同じ版の行が既にあれば消してから書く(再生で二重にならないように)。
        PaidLeaveGrantPolicy::query()->where('version', $event->version)->delete();

        foreach ($event->rows as $row) {
            $policy = new PaidLeaveGrantPolicy([
                'version' => $event->version,
                'continuous_service_months' => $row['continuous_service_months'],
                'grant_days' => $row['grant_days'],
                'effective_from' => $event->effectiveFrom,
                'is_active' => $event->isActive,
            ]);
            $policy->created_at = $event->createdAt();
            $policy->updated_at = $event->createdAt();
            $policy->save();
        }
    }

    public function onPaidLeaveProportionalGrantPolicyVersionPublished(PaidLeaveProportionalGrantPolicyVersionPublished $event): void
    {
        PaidLeaveProportionalGrantPolicy::query()->where('version', $event->version)->delete();

        foreach ($event->rows as $row) {
            $policy = new PaidLeaveProportionalGrantPolicy([
                'version' => $event->version,
                'weekly_scheduled_days_category' => $row['weekly_scheduled_days_category'],
                'continuous_service_months' => $row['continuous_service_months'],
                'grant_days' => $row['grant_days'],
                'effective_from' => $event->effectiveFrom,
                'is_active' => $event->isActive,
            ]);
            $policy->created_at = $event->createdAt();
            $policy->updated_at = $event->createdAt();
            $policy->save();
        }
    }
}
