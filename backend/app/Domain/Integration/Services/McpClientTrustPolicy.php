<?php

namespace App\Domain\Integration\Services;

use App\Models\McpTrustedClient;

/**
 * MCPクライアントの「検証済み」の唯一の判定(docs/changesets/20261220-trusted-mcp-clients 決定1・決定7)。
 *
 * 有効な検証済み = mcpが`verified=true`と署名したクレーム OR backendで組織が認定している(`mcp_trusted_clients`に載っている)。
 * 許可画面の表示(`McpLinkController::show`)と許可(`AuthorizeMcpLinkHandler`→`McpLinkScopePolicy`)は、この判定だけを使う。
 */
class McpClientTrustPolicy
{
    /** 認定の操作に必要な権限(全社の管理権限。管理者ロールだけに付与する)。 */
    public const PERMISSION = 'mcp_client.trust';

    /** 認定の依頼(ワークフロー)の申請対象の種別(`workflow_requests.subject_type`)。subject_idはMCPクライアントの`client_id`。 */
    public const SUBJECT_TYPE = 'mcp_client';

    /**
     * @param  array<string, mixed>  $claims  `McpLinkRequestVerifier::verify`の戻り値
     */
    public function isVerified(array $claims): bool
    {
        return ($claims['verified'] ?? false) === true || $this->isCertified((string) $claims['client_id']);
    }

    /**
     * 組織が認定している(認定済みで、解除されていない)か。
     */
    public function isCertified(string $clientId): bool
    {
        return McpTrustedClient::query()->whereKey($clientId)->exists();
    }
}
