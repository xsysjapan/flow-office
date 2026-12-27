<?php

namespace App\Domain\Integration\Reactors;

use App\Domain\AccessControl\Services\EffectiveAccessResolver;
use App\Domain\EventSourcing\CommandBus;
use App\Domain\EventSourcing\Exceptions\DomainRuleException;
use App\Domain\Integration\Commands\TrustMcpClient;
use App\Domain\Integration\Services\McpClientTrustPolicy;
use App\Domain\Workflow\Events\WorkflowRequestApproved;
use App\Models\McpTrustRequestLink;
use App\Models\User;
use Spatie\EventSourcing\EventHandlers\Reactors\Reactor;

/**
 * MCPクライアントの認定の依頼が承認されたら(`workflow_request.approved`。ワークフロー文脈)、組織として認定する
 * (原則15。同期・1トランザクション。承認者を操作主体にする)。
 *
 * 承認の時点で承認者が`mcp_client.trust`を失っていたら、DomainRuleExceptionで承認ごと失敗させる
 * (承認は巻き戻る。その承認者は却下はできる)。認定の依頼でない承認は、対応表に無いので何もしない。
 * 却下・差戻し・取消では認定しない(このReactorは承認のイベントだけを購読する)。
 */
class TrustMcpClientOnWorkflowRequestApprovedReactor extends Reactor
{
    public function __construct(
        private readonly CommandBus $commandBus,
        private readonly EffectiveAccessResolver $access,
    ) {}

    public function onWorkflowRequestApproved(WorkflowRequestApproved $event): void
    {
        $link = McpTrustRequestLink::query()->find($event->aggregateRootUuid());
        if ($link === null) {
            return;
        }

        $approver = $event->approvedByUserId === null ? null : User::query()->find($event->approvedByUserId);
        if ($approver === null || ! $this->access->hasGlobalPermission($approver, McpClientTrustPolicy::PERMISSION)) {
            throw new DomainRuleException('承認者はこのアプリを認定する権限(mcp_client.trust)を持たないため、承認できません。');
        }

        $this->commandBus->dispatch(new TrustMcpClient(
            clientId: $link->client_id,
            clientName: $link->client_name,
            redirectHost: $link->redirect_host,
            trustedByUserId: $approver->id,
            viaReactor: true,
            initiatedByUserId: $approver->id,
            redirectUris: $link->redirect_uris,
        ));
    }
}
