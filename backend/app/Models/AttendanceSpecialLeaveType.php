<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * 勤怠側の特別休暇の種別の読み取りビュー(id・名前・付与の要否・有効)。特別休暇の種別のイベント
 * (special_leave_type.created・special_leave_type.updated)から AttendanceSpecialLeaveTypeProjector だけが作る派生データ。
 * 勤怠・Export は特別休暇の種別の表(special_leave_types)を読まず、このビューを読む(原則15)。
 * is_active では絞らない(無効にした種別の名前も引けること)。
 */
#[Fillable(['name', 'is_active', 'requires_grant'])]
class AttendanceSpecialLeaveType extends Model
{
    /** 種別のIDは集約のUUID(Projectorがイベントの集約IDを書く)。 */
    public $incrementing = false;

    protected $keyType = 'string';

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'requires_grant' => 'boolean',
        ];
    }
}
