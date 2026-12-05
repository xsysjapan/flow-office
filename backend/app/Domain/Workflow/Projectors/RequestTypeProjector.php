<?php

namespace App\Domain\Workflow\Projectors;

use App\Domain\Workflow\Events\RequestTypeCreated;
use App\Domain\Workflow\Events\RequestTypeUpdated;
use App\Models\RequestType;
use Spatie\EventSourcing\EventHandlers\Projectors\Projector;

/**
 * request_type.* から request_types を作る。
 * 申請種別のIDは集約ID(RequestTypeIds::uuid($code))。作成日時・更新日時はイベントの発生時刻(作り直しで同じ値になる)。
 * 更新のイベントは行が無ければ何もしない(順序非依存。findOrFail を使わない)。
 */
class RequestTypeProjector extends Projector
{
    public function onRequestTypeCreated(RequestTypeCreated $event): void
    {
        $id = $event->aggregateRootUuid();
        $at = $event->createdAt();

        $type = RequestType::query()->find($id) ?? new RequestType;
        $type->id = $id;
        $type->fill($this->attributes($event));
        if (! $type->exists) {
            $type->created_at = $at;
        }
        $type->updated_at = $at;
        $type->save();
    }

    public function onRequestTypeUpdated(RequestTypeUpdated $event): void
    {
        $type = RequestType::query()->find($event->aggregateRootUuid());
        if ($type === null) {
            return;
        }

        $type->fill($this->attributes($event));
        $type->updated_at = $event->createdAt();
        $type->save();
    }

    /** @return array<string, mixed> */
    private function attributes(RequestTypeCreated|RequestTypeUpdated $event): array
    {
        return [
            'code' => $event->code,
            'name' => $event->name,
            'description' => $event->description,
            'form_schema' => $event->formSchema,
            'requires_attachment' => $event->requiresAttachment,
            'attachment_max_size_kb' => $event->attachmentMaxSizeKb,
            'attachment_allowed_extensions' => $event->attachmentAllowedExtensions,
            'eligible_role_codes' => $event->eligibleRoleCodes,
            'requires_backoffice_task' => $event->requiresBackofficeTask,
            'backoffice_task_type' => $event->backofficeTaskType,
            'backoffice_department' => $event->backofficeDepartment,
            'allowed_status_transitions' => $event->allowedStatusTransitions,
            'is_active' => $event->isActive,
        ];
    }
}
