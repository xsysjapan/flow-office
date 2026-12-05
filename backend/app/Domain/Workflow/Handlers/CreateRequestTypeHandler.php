<?php

namespace App\Domain\Workflow\Handlers;

use App\Domain\EventSourcing\Contracts\Command;
use App\Domain\EventSourcing\Contracts\CommandHandler;
use App\Domain\Workflow\Aggregates\RequestTypeAggregate;
use App\Domain\Workflow\Commands\CreateRequestType;
use App\Domain\Workflow\Support\RequestTypeIds;
use App\Models\RequestType;

/**
 * 申請種別を作成する。種別のIDは `code` から決める(RequestTypeIds::uuid。同じ `code` は同じ集約になり、
 * 集約が拒否する=「同じコードの申請種別が既にあります。」)。
 * 省略された項目の既定値(添付不要・バックオフィスタスク不要・有効)はここで決め、イベントに全項目を書く。
 *
 * @implements CommandHandler<CreateRequestType>
 */
class CreateRequestTypeHandler implements CommandHandler
{
    public const DEFAULT_REQUIRES_ATTACHMENT = false;

    public const DEFAULT_REQUIRES_BACKOFFICE_TASK = false;

    public const DEFAULT_IS_ACTIVE = true;

    public function handle(Command $command): RequestType
    {
        assert($command instanceof CreateRequestType);

        $id = RequestTypeIds::uuid($command->code);

        RequestTypeAggregate::retrieve($id)->recordCreated(
            code: $command->code,
            name: $command->name,
            description: $command->description,
            formSchema: $command->formSchema,
            requiresAttachment: $command->requiresAttachment ?? self::DEFAULT_REQUIRES_ATTACHMENT,
            attachmentMaxSizeKb: $command->attachmentMaxSizeKb,
            attachmentAllowedExtensions: $command->attachmentAllowedExtensions,
            eligibleRoleCodes: $command->eligibleRoleCodes,
            requiresBackofficeTask: $command->requiresBackofficeTask ?? self::DEFAULT_REQUIRES_BACKOFFICE_TASK,
            backofficeTaskType: $command->backofficeTaskType,
            backofficeDepartment: $command->backofficeDepartment,
            allowedStatusTransitions: $command->allowedStatusTransitions,
            isActive: $command->isActive ?? self::DEFAULT_IS_ACTIVE,
        )->persist();

        return RequestType::query()->findOrFail($id);
    }
}
