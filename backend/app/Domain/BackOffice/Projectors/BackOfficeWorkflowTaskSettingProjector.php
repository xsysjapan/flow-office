<?php

namespace App\Domain\BackOffice\Projectors;

use App\Domain\Workflow\Events\WorkflowRequestDrafted;
use App\Models\BackOfficeWorkflowTaskSetting;
use Spatie\EventSourcing\EventHandlers\Projectors\Projector;

/**
 * ワークフローID→バックオフィスの設定(backoffice_workflow_task_settings)を作る。申請時点の値(Drafted の backofficeTaskSettings)を写す。
 *
 * requiresTask=true の申請だけ行を作る(false・旧いイベント(項目が無い)は行を作らない)。
 * 承認でタスクを作る(CreateBackOfficeTaskFromApprovalHandler)・遷移を判定する(BackOfficeTaskTransitionPolicy)のは、この表だけを読む。
 * workflow_request_idをキーにupsertする(冪等)。再生成は表を空にしてから作り直す(ReadModelRebuilder)。
 */
class BackOfficeWorkflowTaskSettingProjector extends Projector
{
    public function onWorkflowRequestDrafted(WorkflowRequestDrafted $event): void
    {
        $settings = $event->backofficeTaskSettings;
        if ($settings === null || ! ($settings['requiresTask'] ?? false)) {
            return;
        }

        BackOfficeWorkflowTaskSetting::query()->updateOrCreate(
            ['workflow_request_id' => $event->aggregateRootUuid()],
            [
                'task_type' => $settings['taskType'],
                'assigned_department' => $settings['assignedDepartment'] ?? null,
                'request_type_name' => $settings['requestTypeName'],
                'allowed_status_transitions' => $settings['allowedStatusTransitions'] ?? null,
                'title' => $event->title,
            ],
        );
    }
}
