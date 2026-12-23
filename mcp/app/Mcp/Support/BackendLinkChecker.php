<?php

namespace App\Mcp\Support;

use App\Models\McpAuditLog;
use App\Models\McpUserBackendToken;
use Illuminate\Support\Str;
use Throwable;

/**
 * リフレッシュ時の確認: そのユーザー×クライアントのbackend連携が今も有効か。
 * 判定は BackendSession::needsRevocation と同じ(401、または/access/meの403、または403+account_inactive)。
 * その場合は失効して false(監査 oauth/refresh の revoked 行を記録)。保存行が無い場合も false(再接続が必要)。
 * 403(機能停止・権限不足のルート)・5xx・タイムアウトに加え、無効化中の403(integration_disabled)も
 * 失効条件を満たさないため true(リフレッシュを通す。次のツール呼び出し時に再確認される。
 * 利用者が有効化すれば、同じ連携のまま使える)。
 */
class BackendLinkChecker
{
    public function __construct(private readonly TokenRevoker $revoker) {}

    public function stillValid(int $mcpUserId, string $passportClientId): bool
    {
        $link = McpUserBackendToken::query()
            ->where('mcp_user_id', $mcpUserId)
            ->where('passport_client_id', $passportClientId)
            ->first();

        if ($link === null) {
            return false;
        }

        try {
            (new BackendApiClient($link->getPlainToken(), null, true))->get('/access/me');
        } catch (BackendApiException $e) {
            if (BackendSession::needsRevocation($e->status, '/access/me', $e->body)) {
                $this->revoker->revoke($mcpUserId, $passportClientId);
                McpAuditLog::recordRevocation($mcpUserId, $passportClientId, 'oauth/refresh', (string) Str::uuid(), $e->status, '/access/me');

                return false;
            }
        } catch (Throwable) {
            // 接続失敗・タイムアウト等は失効させない。
        }

        return true;
    }
}
