<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * 勤怠の振替休日ビュー(attendance_shift_swap_requests)。振替休日申請文脈のイベントから
 * AttendanceShiftSwapRequestProjectorだけが書き込む派生データ。問い合わせは
 * App\Domain\Attendance\Support\AttendanceShiftSwapRequests を経由して行う。
 * 日付列は Y-m-d の文字列のまま持つ(検索は whereDate で行う)。
 */
#[Fillable([
    'request_id',
    'employee_id',
    'target_date',
    'substitute_date',
    'status',
])]
class AttendanceShiftSwapRequest extends Model
{
    /** 申請中(ShiftSwapRequested から Approved/Returned/Cancelled まで)。 */
    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_RETURNED = 'returned';

    public const STATUS_CANCELLED = 'cancelled';
}
