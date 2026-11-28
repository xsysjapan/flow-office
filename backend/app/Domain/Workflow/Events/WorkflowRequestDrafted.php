<?php

namespace App\Domain\Workflow\Events;

use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

/**
 * workflow_request.drafted。WorkflowRequestProjectorが集約UUID(aggregateRootUuid() =
 * workflow_requests.id)をキーに行を新規作成する。
 *
 * 他ドメインを対象とする申請(`subjectType`が`attendance_month`/`expense_claim`)の場合、
 * 申請種別マスタを持たないため`requestTypeId`/`requestTypeCode`はnullになる。
 *
 * `resubmissionOf`は「申請し直す」で作った新しい申請の元(差戻しされたワークフローID)。
 * 差戻しは最終の結果で同じワークフローは提出し直せないため、再申請は新しいワークフローになる。
 */
class WorkflowRequestDrafted extends ShouldBeStored
{
    /**
     * @param  array<string, mixed>  $formData
     */
    public function __construct(
        public readonly ?int $requestTypeId,
        public readonly ?string $requestTypeCode,
        public readonly string $applicantUserId,
        public readonly string $title,
        public readonly array $formData,
        public readonly ?string $approverUserId,
        public readonly ?string $subjectType = null,
        public readonly ?string $subjectId = null,
        public readonly ?string $resubmissionOf = null,
    ) {}
}
