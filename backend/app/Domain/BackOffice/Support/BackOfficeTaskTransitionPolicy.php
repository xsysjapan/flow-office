<?php

namespace App\Domain\BackOffice\Support;

use App\Models\BackOfficeTask;
use App\Models\BackOfficeWorkflowTaskSetting;

/**
 * バックオフィスタスクのステータス遷移の許可判定(例外を投げない)。
 * 遷移の許可は申請時点の遷移マスタ(backoffice_workflow_task_settings.allowed_status_transitions)で定義する
 * (docs/11-usecases-backoffice.md「実装上のポイント」)。発生源がワークフローの申請で、対応する行が無い・遷移マスタが null の場合、
 * および workflow_request 以外が発生源のタスクは制限なしとする。
 *
 * 申請種別マスタ(request_types)と workflow_requests は読まない(原則15)。
 */
class BackOfficeTaskTransitionPolicy
{
    public function isAllowed(BackOfficeTask $task, string $newStatus): bool
    {
        if ($task->status === $newStatus) {
            return true;
        }

        if ($task->source_type !== 'workflow_request') {
            return true;
        }

        $transitions = BackOfficeWorkflowTaskSetting::query()
            ->whereKey($task->source_id)
            ->first()
            ?->allowed_status_transitions;
        if ($transitions === null) {
            return true;
        }

        $allowedNextStatuses = $transitions[$task->status] ?? [];

        return in_array($newStatus, $allowedNextStatuses, true);
    }
}
