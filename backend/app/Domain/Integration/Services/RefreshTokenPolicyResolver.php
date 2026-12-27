<?php

namespace App\Domain\Integration\Services;

use App\Domain\Integration\Support\McpRefreshTokenPolicy;

/**
 * MCP連携のリフレッシュトークンの扱い(`rotate`・`reuse`)を導出する(docs/changesets/20261227-trusted-destination 決定10)。
 *
 * - 連携にリダイレクトURIの記録が無い(null・空配列)→ null(接続先の記録なし。mcp側は入れ替える)。
 * - 全てのURIが認定済みの接続先に完全一致し、そのうち全てが`reuse`→ `reuse`。
 * - それ以外(一部が未認定・一部が`rotate`)→ `rotate`。
 * 毎回、接続先のReadModelから導出する(設定変更・解除が次の更新から即時に効く。連携側には保存しない)。
 */
class RefreshTokenPolicyResolver
{
    public function __construct(private readonly McpClientTrustPolicy $trustPolicy) {}

    /**
     * @param  array<int, string>|null  $redirectUris  連携の署名のredirect_uris(記録が無ければnull)
     */
    public function resolve(?array $redirectUris): ?string
    {
        if ($redirectUris === null || $redirectUris === []) {
            return null;
        }

        $rows = $this->trustPolicy->matchedDestinations($redirectUris);
        if ($rows === null) {
            return McpRefreshTokenPolicy::ROTATE;
        }

        return $rows->every(fn ($row) => $row->refresh_token_policy === McpRefreshTokenPolicy::REUSE)
            ? McpRefreshTokenPolicy::REUSE
            : McpRefreshTokenPolicy::ROTATE;
    }
}
