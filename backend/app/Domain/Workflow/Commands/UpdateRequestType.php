<?php

namespace App\Domain\Workflow\Commands;

use App\Domain\EventSourcing\Contracts\Command;

/**
 * 申請種別を更新する(無効化・有効化=isActive の変更を含む)。
 *
 * `changes` は変更する項目だけを、イベントの項目名(camelCase。name・description・formSchema・requiresAttachment・
 * attachmentMaxSizeKb・attachmentAllowedExtensions・eligibleRoleCodes・requiresBackofficeTask・backofficeTaskType・
 * backofficeDepartment・allowedStatusTransitions・isActive)で持つ。含まれない項目は集約の現在値を使う
 * (nullへ消すときは null を含める)。`code` は変更できない: 指定した場合は現在の `code` と同じでなければ拒否される。
 */
class UpdateRequestType implements Command
{
    /**
     * @param  array<string, mixed>  $changes
     */
    public function __construct(
        public readonly string $requestTypeId,
        public readonly array $changes,
        public readonly ?string $code = null,
    ) {}
}
