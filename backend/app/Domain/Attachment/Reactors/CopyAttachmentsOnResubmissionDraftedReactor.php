<?php

namespace App\Domain\Attachment\Reactors;

use App\Domain\Attachment\Commands\UploadAttachment;
use App\Domain\EventSourcing\CommandBus;
use App\Domain\Workflow\Events\WorkflowRequestDrafted;
use App\Models\Attachment;
use Ramsey\Uuid\Uuid;
use Spatie\EventSourcing\EventHandlers\Reactors\Reactor;

/**
 * 「申請し直す」(workflow_request.draftedのresubmissionOf)で作った新しい下書きへ、元の申請の添付を
 * 添付の文脈で複製する(原則15・17。下書きの作成と添付の複製を1回の操作・1トランザクションで記録する)。
 * 添付の必須の判定に通るよう、行を複製する(保存先のファイルは共有する。添付は削除しない)。
 * 添付のIDは(新しい申請ID, 元の添付ID)から決まり、既にあれば何もしない(`UploadAttachment`のviaReactor)。
 */
class CopyAttachmentsOnResubmissionDraftedReactor extends Reactor
{
    public function __construct(private readonly CommandBus $commandBus) {}

    public function onWorkflowRequestDrafted(WorkflowRequestDrafted $event): void
    {
        if ($event->resubmissionOf === null) {
            return;
        }

        $originals = Attachment::query()
            ->where('owner_type', 'workflow_request')
            ->where('owner_id', $event->resubmissionOf)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        foreach ($originals as $original) {
            $this->commandBus->dispatch(new UploadAttachment(
                ownerTypeAlias: 'workflow_request',
                ownerId: $event->aggregateRootUuid(),
                uploadedByUserId: $original->uploaded_by,
                fileName: $original->file_name,
                storedPath: $original->stored_path,
                mimeType: $original->mime_type,
                fileSize: (int) $original->file_size,
                attachmentId: Uuid::uuid5(Uuid::NAMESPACE_URL, "{$event->aggregateRootUuid()}:{$original->id}")->toString(),
                viaReactor: true,
            ));
        }
    }
}
