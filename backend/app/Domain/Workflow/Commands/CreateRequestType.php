<?php

namespace App\Domain\Workflow\Commands;

use App\Domain\EventSourcing\Contracts\Command;

/**
 * 申請種別を1件作成する(1種別=1集約。更新は UpdateRequestType)。
 * 種別のIDは `code` から決まる(RequestTypeIds::uuid)。同じ `code` の再作成は拒否される。
 *
 * 省略可能な項目(null)の既定値(添付不要・バックオフィスタスク不要・有効)は CreateRequestTypeHandler で決めてイベントに全項目を書く。
 */
class CreateRequestType implements Command
{
    /**
     * @param  array<int|string, mixed>  $formSchema
     * @param  list<string>|null  $attachmentAllowedExtensions
     * @param  list<string>|null  $eligibleRoleCodes
     * @param  array<string, list<string>>|null  $allowedStatusTransitions
     */
    public function __construct(
        public readonly string $code,
        public readonly string $name,
        public readonly array $formSchema,
        public readonly ?string $description = null,
        public readonly ?bool $requiresAttachment = null,
        public readonly ?int $attachmentMaxSizeKb = null,
        public readonly ?array $attachmentAllowedExtensions = null,
        public readonly ?array $eligibleRoleCodes = null,
        public readonly ?bool $requiresBackofficeTask = null,
        public readonly ?string $backofficeTaskType = null,
        public readonly ?string $backofficeDepartment = null,
        public readonly ?array $allowedStatusTransitions = null,
        public readonly ?bool $isActive = null,
    ) {}
}
