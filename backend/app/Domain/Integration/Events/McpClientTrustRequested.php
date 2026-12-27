<?php

namespace App\Domain\Integration\Events;

use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

/**
 * mcp_client.trust_requested。社員が管理者(承認者)にMCPクライアントの認定を依頼した(docs/25 UC-I005)。
 * 集約の単位はMCPクライアントの`client_id`(aggregateRootUuid())。承認の依頼(申請)はワークフロー側の
 * Reactor(`DraftAndSubmitWorkflowRequestOnMcpClientTrustRequestedReactor`)が作る。
 */
class McpClientTrustRequested extends ShouldBeStored
{
    public function __construct(
        public readonly string $clientId,
        public readonly string $clientName,
        public readonly string $redirectHost,
        public readonly string $requesterUserId,
        public readonly string $approverUserId,
        public readonly string $purpose,
        /**
         * 依頼時点のリダイレクトURI(署名のredirect_uris)。承認の時点で接続先を認定するために持つ。null=旧イベント。
         *
         * @var array<int, string>|null
         */
        public readonly ?array $redirectUris = null,
    ) {}
}
