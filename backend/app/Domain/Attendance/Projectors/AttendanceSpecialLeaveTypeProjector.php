<?php

namespace App\Domain\Attendance\Projectors;

use App\Domain\SpecialLeave\Events\SpecialLeaveTypeCreated;
use App\Domain\SpecialLeave\Events\SpecialLeaveTypeUpdated;
use App\Models\AttendanceSpecialLeaveType;
use Spatie\EventSourcing\EventHandlers\Projectors\Projector;

/**
 * special_leave_type.* から勤怠側の読み取りビュー attendance_special_leave_types を作る(原則15。購読するだけで、
 * 特別休暇の表 special_leave_types は読まない)。
 * 種別のIDは集約ID(乱数のIDは作らない)。作成日時・更新日時はイベントの発生時刻(作り直しで同じ値になる)。
 * 作成は upsert(同じ種別の作成を再処理しても同じ行になる)。更新は行が無ければ何もしない(順序に依存しない。findOrFail を使わない)。
 */
class AttendanceSpecialLeaveTypeProjector extends Projector
{
    public function onSpecialLeaveTypeCreated(SpecialLeaveTypeCreated $event): void
    {
        $typeId = $event->aggregateRootUuid();
        $at = $event->createdAt();

        // 作成日時は fillable に含めない(fill では入らないため、直接代入する)。
        $type = AttendanceSpecialLeaveType::query()->find($typeId) ?? new AttendanceSpecialLeaveType;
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
        $type = AttendanceSpecialLeaveType::query()->find($event->aggregateRootUuid());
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
