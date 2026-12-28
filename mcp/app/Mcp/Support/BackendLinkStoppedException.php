<?php

namespace App\Mcp\Support;

/**
 * backend/ が連携を止めている(403・error_code が無効化またはブロック)として拒否したことを表す。
 * 理由コードは errorCode(integration_disabled: 連携の無効化 / client_blocked: OAuth2クライアントのブロック)。
 * どちらも連携は失効させない(有効化・ブロック解除で同じトークンのまま再開できる)。ツールのエラーは理由ごとの文言で返す。
 */
class BackendLinkStoppedException extends BackendApiException
{
    public const INTEGRATION_DISABLED_MESSAGE = 'この連携は無効化されています。flow-officeの『API・MCP連携』で有効化してください。';

    public const CLIENT_BLOCKED_MESSAGE = 'このOAuth2クライアントは管理者によってブロックされています。解除されるまで利用できません。管理者に連絡してください。';

    public function __construct(public readonly string $errorCode, int $status, mixed $body)
    {
        parent::__construct(self::messageFor($errorCode), $status, $body);
    }

    public static function messageFor(string $errorCode): string
    {
        return match ($errorCode) {
            BackendSession::STOP_CLIENT_BLOCKED => self::CLIENT_BLOCKED_MESSAGE,
            default => self::INTEGRATION_DISABLED_MESSAGE,
        };
    }
}
