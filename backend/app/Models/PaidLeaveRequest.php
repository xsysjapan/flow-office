<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * 有給申請 (docs/09-usecases-paid-leave.md UC-P003/UC-P004)。承認とバックオフィス処理を
 * 別ステータス系列で管理する方針と同様、汎用申請(workflow_requests)とは独立したステータス
 * 系列として持つ(承認時に attendance_days / paid_leave_grants への反映が必要なため)。
 * 主キーはUUID(HasUuids)。理由はPaidLeaveGrantと同じ(この行自体もPaidLeaveRequestProjectorが
 * stored_eventsから作成・更新する)。
 */
#[Fillable(['id', 'request_group_id', 'user_id', 'approver_user_id', 'status', 'leave_type', 'target_date', 'hours', 'requested_days', 'reason', 'submitted_at', 'approved_at', 'returned_at', 'cancelled_at', 'cancellation_workflow_request_id', 'cancellation_status', 'is_rejection', 'cancellation_is_rejection'])]
class PaidLeaveRequest extends Model
{
    use HasUuids;

    public $incrementing = false;

    protected $keyType = 'string';

    protected function casts(): array
    {
        return [
            'target_date' => 'date',
            'hours' => 'decimal:2',
            'requested_days' => 'decimal:1',
            'submitted_at' => 'datetime',
            'approved_at' => 'datetime',
            'returned_at' => 'datetime',
            'is_rejection' => 'boolean',
            'cancellation_is_rejection' => 'boolean',
            'cancelled_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approver_user_id');
    }

    /**
     * 申請の日(期間・複数日の申請は日ごとに1行。日の昇順)。
     *
     * @return HasMany<PaidLeaveRequestDay, $this>
     */
    public function days(): HasMany
    {
        return $this->hasMany(PaidLeaveRequestDay::class, 'request_id')->orderBy('work_date');
    }
}
