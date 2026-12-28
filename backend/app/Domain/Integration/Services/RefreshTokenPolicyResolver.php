<?php

namespace App\Domain\Integration\Services;

use App\Domain\Integration\Support\McpRefreshTokenPolicy;
use App\Models\OAuthClientState;

/**
 * MCP連携の更新用の鍵(リフレッシュトークン)の扱い(`rotate`・`reuse`)を導出する(docs/changesets/20261227-oauth-client-trust 論点6・仕様確定事項D.13)。
 *
 * - 連携にclient_idの記録が無い(null。個人トークン・旧い連携)→ null(mcp側は入れ替える)。
 * - 記録済みのOAuth2クライアントは、その`refresh_token_policy`。未記録は`rotate`。
 * 毎回、OAuth2クライアントの状態から導出する(変更が次の更新から即時に効く。連携側には保存しない)。機密クライアントは、mcp側が常に入れ替えない。
 */
class RefreshTokenPolicyResolver
{
    public function resolve(?string $clientId): ?string
    {
        if ($clientId === null || $clientId === '') {
            return null;
        }

        $policy = OAuthClientState::query()->whereKey($clientId)->value('refresh_token_policy');

        return $policy === McpRefreshTokenPolicy::REUSE ? McpRefreshTokenPolicy::REUSE : McpRefreshTokenPolicy::ROTATE;
    }
}
