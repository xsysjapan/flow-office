<?php

namespace App\Domain\Integration\Projectors;

use App\Domain\Integration\Services\McpClientTrustPolicy;
use App\Domain\Workflow\Events\WorkflowRequestApproved;
use App\Domain\Workflow\Events\WorkflowRequestCancelled;
use App\Domain\Workflow\Events\WorkflowRequestDrafted;
use App\Domain\Workflow\Events\WorkflowRequestRejected;
use App\Domain\Workflow\Events\WorkflowRequestReturned;
use App\Domain\Workflow\Events\WorkflowRequestSubmitted;
use App\Models\McpTrustRequestLink;
use Spatie\EventSourcing\EventHandlers\Projectors\Projector;

/**
 * 認定の依頼(subject_type=mcp_client のワークフロー)から`mcp_trust_request_links`(対応表)を作る。
 * 行の作成は下書きの時点で、状態は提出・承認・却下・差戻し・取消の各イベントで更新する。
 * 他の申請(subject_typeが違う・無い)の行は作らない(該当する行が無ければ何もしない。順序非依存)。
 */
class McpTrustRequestLinkProjector extends Projector
{
    public function onWorkflowRequestDrafted(WorkflowRequestDrafted $event): void
    {
        if ($event->subjectType !== McpClientTrustPolicy::SUBJECT_TYPE) {
            return;
        }

        McpTrustRequestLink::query()->updateOrCreate(
            ['workflow_request_id' => $event->aggregateRootUuid()],
            [
                'client_id' => (string) $event->subjectId,
                'client_name' => (string) ($event->formData['client_name'] ?? ''),
                'redirect_host' => (string) ($event->formData['redirect_host'] ?? ''),
                'requester_user_id' => $event->applicantUserId,
                'approver_user_id' => $event->approverUserId,
                'purpose' => (string) ($event->formData['purpose'] ?? ''),
                'redirect_uris' => $event->formData['redirect_uris'] ?? null,
                'status' => McpTrustRequestLink::STATUS_DRAFT,
            ],
        );
    }

    public function onWorkflowRequestSubmitted(WorkflowRequestSubmitted $event): void
    {
        $this->update($event->aggregateRootUuid(), [
            'approver_user_id' => $event->approverUserId,
            'status' => McpTrustRequestLink::STATUS_PENDING,
        ]);
    }

    public function onWorkflowRequestApproved(WorkflowRequestApproved $event): void
    {
        $this->update($event->aggregateRootUuid(), ['status' => McpTrustRequestLink::STATUS_APPROVED]);
    }

    public function onWorkflowRequestRejected(WorkflowRequestRejected $event): void
    {
        $this->update($event->aggregateRootUuid(), ['status' => McpTrustRequestLink::STATUS_REJECTED]);
    }

    public function onWorkflowRequestReturned(WorkflowRequestReturned $event): void
    {
        $this->update($event->aggregateRootUuid(), ['status' => McpTrustRequestLink::STATUS_RETURNED]);
    }

    /**
     * 承認前(下書き・承認待ち)の取消は取り下げ、承認後の取消は取消。取消前の状態で判定する。
     */
    public function onWorkflowRequestCancelled(WorkflowRequestCancelled $event): void
    {
        $link = McpTrustRequestLink::query()->find($event->aggregateRootUuid());
        if ($link === null) {
            return;
        }

        if ($link->status === McpTrustRequestLink::STATUS_DRAFT || $link->status === McpTrustRequestLink::STATUS_PENDING) {
            $link->update(['status' => McpTrustRequestLink::STATUS_WITHDRAWN]);
        } elseif ($link->status === McpTrustRequestLink::STATUS_APPROVED) {
            $link->update(['status' => McpTrustRequestLink::STATUS_CANCELLED]);
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function update(string $workflowRequestId, array $attributes): void
    {
        McpTrustRequestLink::query()->whereKey($workflowRequestId)->update($attributes);
    }
}
