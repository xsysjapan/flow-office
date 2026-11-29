<?php

namespace App\Domain\Workflow\Support;

use App\Models\RequestType;

/**
 * 申請種別マスタのバックオフィスの設定を、申請時点の値の配列にする(WorkflowRequestDrafted::backofficeTaskSettings)。
 *
 * 起票の入口(DraftWorkflowRequestHandler)と、既存の Drafted の移行(events:backfill-workflow-drafted-backoffice-settings)が
 * 同じ規則で作る。既定の処理区分(taskType)もここで決めて、イベントに実際の値を入れる。
 */
final class BackOfficeTaskSettingsSnapshot
{
    public const DEFAULT_TASK_TYPE = 'general_affairs';

    /**
     * @return array{requiresTask: bool, taskType: string, assignedDepartment: ?string, requestTypeName: string, allowedStatusTransitions: ?array<string, list<string>>}
     */
    public static function fromRequestType(RequestType $requestType): array
    {
        return [
            'requiresTask' => (bool) $requestType->requires_backoffice_task,
            'taskType' => $requestType->backoffice_task_type ?? self::DEFAULT_TASK_TYPE,
            'assignedDepartment' => $requestType->backoffice_department,
            'requestTypeName' => $requestType->name,
            'allowedStatusTransitions' => $requestType->allowed_status_transitions,
        ];
    }
}
