<?php

namespace App\Domain\Workflow\Handlers;

use App\Domain\EventSourcing\Contracts\Command;
use App\Domain\EventSourcing\Contracts\CommandHandler;
use App\Domain\EventSourcing\Exceptions\DomainRuleException;
use App\Domain\Workflow\Aggregates\WorkflowRequestAggregate;
use App\Domain\Workflow\Commands\ApproveWorkflowRequest;
use App\Domain\Workflow\Support\WorkflowRequestNotificationContent;
use App\Jobs\SendNotificationJob;
use App\Models\User;
use App\Models\WorkflowRequest;
use App\Models\WorkflowRequestStatus;
use App\Support\OperationContext;
use App\Support\OperationContextHolder;

/**
 * @implements CommandHandler<ApproveWorkflowRequest>
 */
class ApproveWorkflowRequestHandler implements CommandHandler
{
    /** MCPクライアントの認定の依頼の申請(`McpClientTrustPolicy::SUBJECT_TYPE`と同じ値。文脈をまたぐ定数の参照を避ける)。 */
    private const MCP_CLIENT_SUBJECT_TYPE = 'mcp_client';

    public function __construct(private readonly OperationContextHolder $operationContext) {}

    public function handle(Command $command): WorkflowRequest
    {
        assert($command instanceof ApproveWorkflowRequest);

        $workflowRequest = WorkflowRequest::query()->findOrFail($command->workflowRequestId);

        // 連携(AIアプリ)からは、MCPクライアントを組織として認定する申請を承認させない(画面からのみ。変更セット 20261224-mcp-approvals 決定3)。
        // Reactorの連鎖(viaReactor)と、ワークフロー以外の操作経路(端末・システム)は対象外。
        if (! $command->viaReactor
            && $workflowRequest->subject_type === self::MCP_CLIENT_SUBJECT_TYPE
            && $this->operationContext->current()->operationRoute === OperationContext::ROUTE_INTEGRATION
        ) {
            throw new DomainRuleException('このアプリの認定は、連携からは承認できません。画面から行ってください。');
        }

        if ($workflowRequest->status !== WorkflowRequestStatus::SUBMITTED) {
            // Reactorからの承認は、既に承認済み(提出済み以外)なら何もせず正常終了する(冪等)。
            if ($command->viaReactor) {
                return $workflowRequest;
            }

            throw new DomainRuleException('提出済みの申請のみ承認できます。');
        }

        // approvedByUserIdがnullの場合は経費精算等のapproval_skip_thresholdによる自動承認
        // (Reactor経由のシステム操作)であり、承認者本人によるリクエストではないためチェックを
        // スキップする。viaReactorの承認も承認者本人によるリクエストではないためスキップする。
        if (! $command->viaReactor && $command->approvedByUserId !== null && $workflowRequest->approver_user_id !== $command->approvedByUserId) {
            throw new DomainRuleException('指定された承認者のみ承認できます。');
        }

        // Reactor経由の承認は記録する承認者IDに連鎖の起点の操作者(initiatedByUserId)を使う。
        $approvedByUserId = $command->viaReactor ? $command->initiatedByUserId : $command->approvedByUserId;

        // このイベントを App\Domain\BackOffice\Reactors\CreateBackOfficeTaskOnApprovalReactor が
        // 購読し、必要な申請種別ならバックオフィスタスクを自動生成する (UC-B001)。
        WorkflowRequestAggregate::retrieve($workflowRequest->id)
            ->approve($approvedByUserId)
            ->persist();

        $workflowRequest->refresh();

        $applicant = User::find($workflowRequest->applicant_user_id);
        if ($applicant !== null) {
            $content = WorkflowRequestNotificationContent::forApproved($workflowRequest);

            SendNotificationJob::enqueue(
                recipient: $applicant,
                title: $content->title,
                summary: $content->summary,
                detailUrl: $content->detailUrl,
            );
        }

        return $workflowRequest;
    }
}
