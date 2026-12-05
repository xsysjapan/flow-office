<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * ワークフローID→月次勤怠の対応(attendance_month_workflow_links)。
 * 派生データで、AttendanceWorkflowLinkProjector だけが書き込む。主キーはワークフローのUUID
 * (イベントの集約IDをそのまま使い、DB採番しない)。
 */
#[Fillable(['workflow_request_id', 'attendance_month_id', 'stored_event_id'])]
class AttendanceMonthWorkflowLink extends Model
{
    protected $primaryKey = 'workflow_request_id';

    public $incrementing = false;

    protected $keyType = 'string';
}
