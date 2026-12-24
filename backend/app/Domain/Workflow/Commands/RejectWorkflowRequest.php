<?php

namespace App\Domain\Workflow\Commands;

use App\Domain\EventSourcing\Contracts\Command;

/**
 * UC-L09相当: 承認者が申請を却下する(最終状態。取消・同じIDでの提出は不可。再申請は新しい申請)。
 * 業務と連携した申請も却下できる(業務側は差戻しと同じ結果。changeset 20261224-rejection-final-state)。
 * MCPクライアントの認定の依頼は却下できない。
 */
class RejectWorkflowRequest implements Command
{
    public function __construct(
        public readonly string $workflowRequestId,
        public readonly string $rejectedByUserId,
        public readonly string $reason,
    ) {}
}
