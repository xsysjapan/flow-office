<?php

namespace App\Domain\Workflow\Reactors;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\Integration\Events\McpClientTrustRequested;
use App\Domain\Integration\Services\McpClientTrustPolicy;
use App\Domain\Workflow\Commands\DraftWorkflowRequest;
use App\Domain\Workflow\Commands\SubmitWorkflowRequest;
use Illuminate\Support\Str;
use Spatie\EventSourcing\EventHandlers\Reactors\Reactor;

/**
 * MCPクライアントの認定の依頼(`mcp_client.trust_requested`。Integration文脈)を受けて、
 * 承認を求める申請(subject_type=mcp_client)を下書きし、そのまま提出する(原則15・17。同期・1トランザクション)。
 * 申請種別マスタは使わない(経費精算・月次勤怠と同じ、subject型の申請)。
 * 申請フォームの値(クライアント名・接続先ホスト・利用目的)は、依頼のイベントの値をそのまま入れる。
 * 依頼の判定(認定済み・依頼者の権限・承認者の権限・重複)はIntegration側のHandlerで済んでいる。
 */
class DraftAndSubmitWorkflowRequestOnMcpClientTrustRequestedReactor extends Reactor
{
    public function __construct(private readonly CommandBus $commandBus) {}

    public function onMcpClientTrustRequested(McpClientTrustRequested $event): void
    {
        $draft = $this->commandBus->dispatch(new DraftWorkflowRequest(
            requestTypeCode: null,
            applicantUserId: $event->requesterUserId,
            title: Str::limit('アプリ利用の依頼: '.$event->clientName, 255, ''),
            formData: [
                'client_name' => $event->clientName,
                'redirect_host' => $event->redirectHost,
                'purpose' => $event->purpose,
                // 承認の時点で接続先を認定するため、依頼時点のリダイレクトURIを持つ(接続先の記録。旧い依頼はnull)。
                'redirect_uris' => $event->redirectUris,
            ],
            approverUserId: $event->approverUserId,
            subjectType: McpClientTrustPolicy::SUBJECT_TYPE,
            subjectId: $event->clientId,
        ));

        // 承認者は依頼の判定で確かめた者。提出者は依頼者(連鎖の起点の操作者)。
        $this->commandBus->dispatch(new SubmitWorkflowRequest(
            workflowRequestId: $draft->id,
            submittedByUserId: $event->requesterUserId,
            approverUserId: $event->approverUserId,
            viaReactor: true,
            initiatedByUserId: $event->requesterUserId,
        ));
    }
}
