<?php

namespace App\Domain\Integration\Services;

/**
 * OAuth2クライアント(MCPクライアント)の登録・変更・削除の権限(docs/changesets/20261224-admin-oauth-client-management 決定8)。
 * 全社(global)の権限。自動信頼ルールとブロックの管理は別の権限`oauth_client.trust`(`ApplicationClientTrustPolicy::PERMISSION`)。登録時の信頼の選択に追加の権限は要らない。
 */
class OAuthClientManagePolicy
{
    public const PERMISSION = 'oauth_client.manage';
}
