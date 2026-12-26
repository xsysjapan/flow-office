<?php

namespace App\Mcp\Support;

use App\Models\McpUser;
use App\Models\McpUserBackendToken;
use Laravel\Passport\Passport;

/**
 * backendが失効条件を満たす形で連携を拒否した(BackendSession::needsRevocation。401・account_inactive・/access/meの403)
 * ユーザー×クライアントについて、Passportのaccess・refreshトークンを失効し、
 * 使えなくなったbackend連携トークンの保存行を削除する。再接続(承認ページ経由)が必要になる。
 *
 * 失効の前に連携ID(integration_id)と持ち主のメールを取得し、削除の後に backend へ通知する(reason=token_revoked)。
 * 通知の失敗は失効の成立を妨げず、例外も外へ出さない(IntegrationRevocationNotifier)。
 */
class TokenRevoker
{
    public function __construct(private readonly IntegrationRevocationNotifier $notifier) {}

    public function revoke(int $mcpUserId, string $passportClientId): void
    {
        $link = McpUserBackendToken::query()
            ->where('mcp_user_id', $mcpUserId)
            ->where('passport_client_id', $passportClientId)
            ->first();
        $integrationId = $link?->integration_id;
        $ownerEmail = $integrationId === null ? null : McpUser::query()->whereKey($mcpUserId)->value('email');

        $tokenIds = Passport::token()->newQuery()
            ->where('user_id', $mcpUserId)
            ->where('client_id', $passportClientId)
            ->pluck('id');

        Passport::token()->newQuery()->whereIn('id', $tokenIds)->update(['revoked' => true]);
        // 使用済み(rotated)の行はそのまま残す。未失効の行だけを revoked_other にする(系列の失効はしない)。
        Passport::refreshToken()->newQuery()->whereIn('access_token_id', $tokenIds)->where('revoked', false)
            ->update(['revoked' => true, 'revoked_reason' => 'revoked_other']);

        McpUserBackendToken::query()
            ->where('mcp_user_id', $mcpUserId)
            ->where('passport_client_id', $passportClientId)
            ->delete();

        if ($integrationId !== null && is_string($ownerEmail) && $ownerEmail !== '') {
            $this->notifier->notify((string) $integrationId, IntegrationRevocationNotifier::REASON_TOKEN_REVOKED, $ownerEmail);
        }
    }
}
