<?php

namespace App\Domain\Workflow\Events;

use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

/**
 * request_type.updated
 *
 * 申請種別の属性が変更されたことを表す(無効化・有効化=isActive の変更を含む)。全項目を持つ(差分にしない。
 * 省略された項目は更新前の値を入れてある)。`code` は変更できないため、作成時と同じ値が入る。
 */
class RequestTypeUpdated extends ShouldBeStored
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
        public readonly ?string $description,
        public readonly array $formSchema,
        public readonly bool $requiresAttachment,
        public readonly ?int $attachmentMaxSizeKb,
        public readonly ?array $attachmentAllowedExtensions,
        public readonly ?array $eligibleRoleCodes,
        public readonly bool $requiresBackofficeTask,
        public readonly ?string $backofficeTaskType,
        public readonly ?string $backofficeDepartment,
        public readonly ?array $allowedStatusTransitions,
        public readonly bool $isActive,
    ) {}
}
