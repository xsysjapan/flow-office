<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * ワークフローID→勤怠確定取消依頼の対応(attendance_confirmation_revert_workflow_links)。
 * 派生データで、AttendanceWorkflowLinkProjector だけが書き込む。主キーはワークフローのUUID
 * (イベントの集約IDをそのまま使い、DB採番しない)。
 */
#[Fillable(['workflow_request_id', 'applicant_user_id', 'target_year_month', 'reason'])]
class AttendanceConfirmationRevertWorkflowLink extends Model
{
    protected $primaryKey = 'workflow_request_id';

    public $incrementing = false;

    protected $keyType = 'string';
}
