<?php

namespace App\Domain\Integration\Support;

/**
 * 連携の停止の理由(`application_integration.revoked`の`reason`・`application_integrations.revoked_reason`)の許可値
 * (docs/changesets/20261223-integration-revocation-sync 決定6)。自由文字列を保存しない。
 *
 * mcpからの通知(`token_revoked`・`replaced`)は`McpLinkRevokeController`で`mcp_token_revoked`・`replaced`へ写像する。
 */
final class IntegrationRevocationReason
{
    /** 本人が停止した。 */
    public const USER = 'user';

    /** 管理者が他の利用者の連携を停止した。 */
    public const ADMIN = 'admin';

    /** 利用者が退職・無効化された(利用者の状態。Reactorと運用コマンド)。 */
    public const ACCOUNT_INACTIVE = 'account_inactive';

    /** mcpが自分のトークンを失効した(通知の`token_revoked`)。 */
    public const MCP_TOKEN_REVOKED = 'mcp_token_revoked';

    /** 再接続で新しい連携に置き換えられた(通知の`replaced`)。 */
    public const REPLACED = 'replaced';

    /** コードの期限が切れても交換されなかった連携。 */
    public const UNLINKED = 'unlinked';

    /** MCP連携の一括停止(運用コマンド)。 */
    public const REVOKE_ALL = 'revoke_all';

    /** 管理者がOAuthアプリ(MCPクライアント)を削除した(`mcp_client.deleted`のReactor。docs/changesets/20261224-admin-oauth-client-management 決定6)。 */
    public const CLIENT_DELETED = 'client_deleted';

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return [
            self::USER,
            self::ADMIN,
            self::ACCOUNT_INACTIVE,
            self::MCP_TOKEN_REVOKED,
            self::REPLACED,
            self::UNLINKED,
            self::REVOKE_ALL,
            self::CLIENT_DELETED,
        ];
    }
}
