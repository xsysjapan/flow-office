<?php

namespace App\Domain\Integration\Services;

/**
 * OAuth2クライアント(MCPクライアント)の登録・変更・削除の権限(docs/changesets/20261224-admin-oauth-client-management 決定8)。
 * 全社(global)の権限。認定は別の権限`mcp_client.trust`(`McpClientTrustPolicy::PERMISSION`)で、登録時に認定を選ぶには両方が必要。
 */
class McpClientManagePolicy
{
    public const PERMISSION = 'mcp_client.manage';
}
