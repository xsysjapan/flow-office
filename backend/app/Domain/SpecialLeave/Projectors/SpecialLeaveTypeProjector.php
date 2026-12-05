<?php

namespace App\Domain\SpecialLeave\Projectors;

use App\Domain\SpecialLeave\Events\SpecialLeaveTypeCreated;
use App\Domain\SpecialLeave\Events\SpecialLeaveTypeUpdated;
use App\Models\SpecialLeaveType;
use Spatie\EventSourcing\EventHandlers\Projectors\Projector;

/**
 * special_leave_type.* から special_leave_types を作る。
 * 種別のIDは集約ID(乱数のIDは作らない)。作成日時・更新日時はイベントの発生時刻(作り直しで同じ値になる)。
 * 更新のイベントは行が無ければ何もしない(順序非依存。findOrFail を使わない)。
 */
class SpecialLeaveTypeProjector extends Projector
{
    public function onSpecialLeaveTypeCreated(SpecialLeaveTypeCreated $event): void
    {
        $typeId = $event->aggregateRootUuid();
        $at = $event->createdAt();

        // 作成日時は fillable に含めない(fill では入らないため、直接代入する)。
        $type = SpecialLeaveType::query()->find($typeId) ?? new SpecialLeaveType;
        $type->id = $typeId;
        $type->fill([
            'name' => $event->name,
            'is_active' => $event->isActive,
            'requires_grant' => $event->requiresGrant,
        ]);
        if (! $type->exists) {
            $type->created_at = $at;
        }
        $type->updated_at = $at;
        $type->save();
    }

    public function onSpecialLeaveTypeUpdated(SpecialLeaveTypeUpdated $event): void
    {
        $type = SpecialLeaveType::query()->find($event->aggregateRootUuid());
        if ($type === null) {
            return;
        }

        $type->fill([
            'name' => $event->name,
            'is_active' => $event->isActive,
            'requires_grant' => $event->requiresGrant,
        ]);
        $type->updated_at = $event->createdAt();
        $type->save();
    }
}
