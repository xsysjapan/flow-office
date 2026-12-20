<?php

namespace App\Mcp\Support;

use App\Models\McpUserBackendToken;
use Laravel\Passport\Passport;

/**
 * backendが連携を拒否した(401/403)ユーザー×クライアントについて、Passportのaccess・refreshトークンを失効し、
 * 使えなくなったbackend連携トークンの保存行を削除する。再接続(承認ページ経由)が必要になる。
 */
class TokenRevoker
{
    public function revoke(int $mcpUserId, string $passportClientId): void
    {
        $tokenIds = Passport::token()->newQuery()
            ->where('user_id', $mcpUserId)
            ->where('client_id', $passportClientId)
            ->pluck('id');

        Passport::token()->newQuery()->whereIn('id', $tokenIds)->update(['revoked' => true]);
        Passport::refreshToken()->newQuery()->whereIn('access_token_id', $tokenIds)->update(['revoked' => true]);

        McpUserBackendToken::query()
            ->where('mcp_user_id', $mcpUserId)
            ->where('passport_client_id', $passportClientId)
            ->delete();
    }
}
