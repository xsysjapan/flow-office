<?php

namespace App\OAuth;

use App\Models\McpClient;
use App\Models\McpUserBackendToken;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;

/**
 * OAuth2クライアントの削除(管理者の内部API)。1トランザクションで次を行う
 * (docs/changesets/20261224-admin-oauth-client-management R1):
 * 1. アクセストークン・リフレッシュトークン・認可コードを revoked にする
 * 2. mcp_user_backend_tokens(passport_client_id一致)を削除する
 * 3. クライアント行をハード削除する(revoked=true 方式は採らない。ClientRepository::delete は使わない)
 *
 * TokenRevoker は使わない(backendへ失効通知を送らない)。backendは mcp_client.deleted を受けて連携を削除する。
 * 存在しないidは何もしない(冪等)。
 */
class ClientDeleter
{
    public function delete(string $clientId): void
    {
        DB::transaction(function () use ($clientId): void {
            // リフレッシュトークンは client_id を持たないため、そのクライアントのアクセストークン経由で絞る
            // 使用済み(rotated)の行はそのまま残す。未失効の行だけを revoked_other にする(系列の失効はしない)。
            Passport::refreshToken()->newQuery()
                ->whereIn('access_token_id', Passport::token()->newQuery()->select('id')->where('client_id', $clientId))
                ->where('revoked', false)
                ->update(['revoked' => true, 'revoked_reason' => 'revoked_other']);
            Passport::token()->newQuery()->where('client_id', $clientId)->update(['revoked' => true]);
            Passport::authCode()->newQuery()->where('client_id', $clientId)->update(['revoked' => true]);

            McpUserBackendToken::query()->where('passport_client_id', $clientId)->delete();

            McpClient::query()->whereKey($clientId)->delete();
        });
    }
}
