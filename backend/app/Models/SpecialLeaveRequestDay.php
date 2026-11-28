<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * 特別休暇申請の日の子テーブル(special_leave_request_days)。期間・複数日の1つの申請は日ごとに1行を持つ。
 * SpecialLeaveRequestProjectorだけが申請のイベント(`days()`)から書き込む派生データ。
 * work_dateはdateキャストを付けない(保存はY-m-d。検索はwhereDate)。
 */
#[Fillable(['request_id', 'work_date'])]
class SpecialLeaveRequestDay extends Model
{
    public $timestamps = false;
}
