<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * ワークフローID→振替休日申請の対応(shift_swap_workflow_links)。
 * 派生データで、ShiftSwapWorkflowLinkProjector だけが書き込む。主キーはワークフローのUUID
 * (イベントの集約IDをそのまま使い、DB採番しない)。
 */
#[Fillable(['workflow_request_id', 'shift_swap_request_id'])]
class ShiftSwapWorkflowLink extends Model
{
    protected $primaryKey = 'workflow_request_id';

    public $incrementing = false;

    protected $keyType = 'string';
}
