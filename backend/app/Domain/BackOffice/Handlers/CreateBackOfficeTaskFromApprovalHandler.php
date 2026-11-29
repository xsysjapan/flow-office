<?php

namespace App\Domain\BackOffice\Handlers;

use App\Domain\BackOffice\Aggregates\BackOfficeTaskAggregate;
use App\Domain\BackOffice\Commands\CreateBackOfficeTaskFromApproval;
use App\Domain\EventSourcing\Contracts\Command;
use App\Domain\EventSourcing\Contracts\CommandHandler;
use App\Domain\Notification\NotificationRecipients;
use App\Jobs\SendNotificationJob;
use App\Models\BackOfficeTask;
use App\Models\BackOfficeWorkflowTaskSetting;
use App\Models\Role;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * UC-B001: バックオフィスタスクを自動作成する。
 *
 * タスクは申請時点の設定(backoffice_workflow_task_settings。Drafted の backofficeTaskSettings から作られる)だけで作る。
 * workflow_requests・request_types は読まない(原則15)。対応する行が無い申請(バックオフィスのタスクを作らない申請・
 * 申請種別マスタを持たない申請)は何もしない。
 *
 * @implements CommandHandler<CreateBackOfficeTaskFromApproval>
 */
class CreateBackOfficeTaskFromApprovalHandler implements CommandHandler
{
    public function handle(Command $command): ?BackOfficeTask
    {
        assert($command instanceof CreateBackOfficeTaskFromApproval);

        $setting = BackOfficeWorkflowTaskSetting::query()->find($command->workflowRequestId);
        if ($setting === null) {
            return null;
        }

        $title = "{$setting->request_type_name}: {$setting->title}";

        $backOfficeTaskId = (string) Str::uuid();

        BackOfficeTaskAggregate::retrieve($backOfficeTaskId)
            ->create(
                sourceType: 'workflow_request',
                sourceId: $setting->getKey(),
                taskType: $setting->task_type,
                title: $title,
                assignedDepartment: $setting->assigned_department,
                dueOn: Carbon::now()->addDays(7)->toDateString(),
            )
            ->persist();

        $task = BackOfficeTask::query()->findOrFail($backOfficeTaskId);
        $summary = "「{$task->title}」が{$task->assigned_department}の未担当タスクに追加されました。";

        // まだ個人には割り当てられていない(UC-B002で割当時に本人へ通知する)ため、
        // バックオフィス担当ロール全体へ通知する。
        foreach (NotificationRecipients::byRoles([Role::BACKOFFICE_STAFF]) as $recipient) {
            SendNotificationJob::enqueue(
                recipient: $recipient,
                title: 'バックオフィスタスク作成',
                summary: $summary,
                detailUrl: null,
            );
        }

        return $task;
    }
}
