<?php

namespace App\Domain\Workflow\Events;

use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

/**
 * workflow_request.drafted。WorkflowRequestProjectorが集約UUID(aggregateRootUuid() =
 * workflow_requests.id)をキーに行を新規作成する。
 *
 * `requestTypeId`は申請種別のID(UUID文字列。RequestTypeIds::uuid(code))。リリース移行(events:migrate-request-types)の前の
 * 過去イベントには整数が入っている(移行で書き換える)。
 *
 * 他ドメインを対象とする申請(`subjectType`が`attendance_month`/`expense_claim`)の場合、
 * 申請種別マスタを持たないため`requestTypeId`/`requestTypeCode`はnullになる。
 *
 * `resubmissionOf`は「申請し直す」で作った新しい申請の元(差戻しされたワークフローID)。
 * 差戻しは最終の結果で同じワークフローは提出し直せないため、再申請は新しいワークフローになる。
 *
 * `backofficeTaskSettings`は申請種別マスタ(request_types)を持つ申請の、バックオフィスの設定の申請時点の値
 * (起票の入口がマスタの値を入れる。keys: requiresTask・taskType・assignedDepartment・requestTypeName・
 * allowedStatusTransitions)。承認時点のマスタの値ではなく、申請時点の値でバックオフィスのタスクを作る・遷移を判定するために持つ。
 * 旧いイベントには無い(null)。リリース移行(docs/27 3.15。完了済み・実装は削除済み)で既存のイベントには補った。
 */
class WorkflowRequestDrafted extends ShouldBeStored
{
    /**
     * @param  array<string, mixed>  $formData
     */
    public function __construct(
        public readonly ?string $requestTypeId,
        public readonly ?string $requestTypeCode,
        public readonly string $applicantUserId,
        public readonly string $title,
        public readonly array $formData,
        public readonly ?string $approverUserId,
        public readonly ?string $subjectType = null,
        public readonly ?string $subjectId = null,
        public readonly ?string $resubmissionOf = null,
        public readonly ?array $backofficeTaskSettings = null,
    ) {}
}
