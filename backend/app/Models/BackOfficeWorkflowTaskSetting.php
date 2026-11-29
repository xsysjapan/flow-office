<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * ワークフローID→バックオフィスの設定(backoffice_workflow_task_settings)。申請時点の値。
 * 派生データで、BackOfficeWorkflowTaskSettingProjector だけが書き込む。主キーはワークフローのUUID。
 * 承認によるタスクの作成と、タスクのステータス遷移の判定(allowed_status_transitions)はこの表だけで行う。
 */
#[Fillable(['workflow_request_id', 'task_type', 'assigned_department', 'request_type_name', 'allowed_status_transitions', 'title'])]
class BackOfficeWorkflowTaskSetting extends Model
{
    protected $table = 'backoffice_workflow_task_settings';

    protected $primaryKey = 'workflow_request_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected function casts(): array
    {
        return [
            'allowed_status_transitions' => 'array',
        ];
    }
}
