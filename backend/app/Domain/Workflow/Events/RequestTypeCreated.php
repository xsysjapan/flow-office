<?php

namespace App\Domain\Workflow\Events;

use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

/**
 * request_type.created
 *
 * 申請種別が作成されたことを表す。全項目を持つ(差分にしない)。
 * 集約ID(aggregate_root_uuid)が申請種別のID(RequestTypeIds::uuid($code))。作り直し(再生)で同じ行を作るため、
 * 既定値を決めた後の値を書く。`export_amount_field`(廃止)は持たない。
 */
class RequestTypeCreated extends ShouldBeStored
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
