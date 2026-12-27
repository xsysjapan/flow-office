<?php

namespace App\Domain\Integration\Services;

use App\Domain\Integration\Support\McpDestinationUri;
use App\Models\McpTrustedClient;
use App\Models\McpTrustedDestination;
use Illuminate\Support\Collection;

/**
 * MCPクライアントの「検証済み」の唯一の判定(docs/changesets/20261220-trusted-mcp-clients 決定1・決定7。
 * 接続先の判定は docs/changesets/20261227-trusted-destination 決定5)。
 *
 * 有効な検証済み =
 *   (1) mcpが`verified=true`と署名したクレーム
 *   OR (2) backendで組織がクライアント(client_id)を認定している(`mcp_trusted_clients`に載っている)
 *   OR (3) 署名された`redirect_uris`が空でなく、その全てのURIが、認定済みの接続先(`mcp_trusted_destinations`)に完全一致する。
 *
 * 許可画面の表示(`McpLinkController::show`)と許可(`AuthorizeMcpLinkHandler`→`McpLinkScopePolicy`)は、この判定だけを使う。
 * リフレッシュトークンの扱い(`RefreshTokenPolicyResolver`)も、接続先の一致をこの判定の`matchedDestinations`で導く。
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
        return ($claims['verified'] ?? false) === true
            || $this->isCertified((string) $claims['client_id'])
            || $this->isDestinationTrusted($claims['redirect_uris'] ?? []);
    }

    /**
     * 組織が認定している(認定済みで、解除されていない)か。
     */
    public function isCertified(string $clientId): bool
    {
        return McpTrustedClient::query()->whereKey($clientId)->exists();
    }

    /**
     * 署名された`redirect_uris`の全てが、認定済みの接続先に完全一致するか(空配列・1つでも一致しないURIがあればfalse)。
     *
     * @param  array<int, string>  $redirectUris
     */
    public function isDestinationTrusted(array $redirectUris): bool
    {
        return $this->matchedDestinations($redirectUris) !== null;
    }

    /**
     * `isDestinationTrusted`が真のときの、一致した接続先の行。偽なら null。
     *
     * @param  array<int, string>  $redirectUris
     * @return Collection<int, McpTrustedDestination>|null
     */
    public function matchedDestinations(array $redirectUris): ?Collection
    {
        if ($redirectUris === []) {
            return null;
        }

        $ids = [];
        foreach ($redirectUris as $uri) {
            $normalized = McpDestinationUri::normalize($uri);
            if ($normalized === null) {
                return null;
            }
            $ids[] = McpDestinationUri::destinationId($normalized);
        }
        $ids = array_values(array_unique($ids));

        $rows = McpTrustedDestination::query()->whereIn('destination_id', $ids)->get();

        return $rows->count() === count($ids) ? $rows : null;
    }
}
