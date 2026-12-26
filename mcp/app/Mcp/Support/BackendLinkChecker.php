<?php

namespace App\Mcp\Support;

use App\Models\McpAuditLog;
use App\Models\McpUserBackendToken;
use Illuminate\Support\Str;
use Throwable;

/**
 * リフレッシュ時の確認: そのユーザー×クライアントのbackend連携が今も有効か。
 * 判定は BackendSession::needsRevocation と同じ(401、または/access/meの403、または403+account_inactive)。
 * その場合は失効して valid=false(監査 oauth/refresh の revoked 行を記録)。保存行が無い場合も valid=false(再接続が必要)。
 * 403(機能停止・権限不足のルート)・5xx・タイムアウトに加え、無効化中の403(integration_disabled)も
 * 失効条件を満たさないため valid=true(リフレッシュを通す。次のツール呼び出し時に再確認される。
 * 利用者が有効化すれば、同じ連携のまま使える)。
 */
class BackendLinkChecker
{
    public function __construct(private readonly TokenRevoker $revoker) {}

    /**
     * @return array{valid: bool, reason: string, status: ?int, path: ?string}
     *                                                                       reason は ok・backend_link_missing(連携の行なし)・backend_check_failed(backendの確認で失効条件)
     */
    public function check(int $mcpUserId, string $passportClientId): array
    {
        $link = McpUserBackendToken::query()
            ->where('mcp_user_id', $mcpUserId)
            ->where('passport_client_id', $passportClientId)
            ->first();

        if ($link === null) {
            return ['valid' => false, 'reason' => 'backend_link_missing', 'status' => null, 'path' => null];
        }

        try {
            (new BackendApiClient($link->getPlainToken(), null, true))->get('/access/me');
        } catch (BackendApiException $e) {
            if (BackendSession::needsRevocation($e->status, '/access/me', $e->body)) {
                $this->revoker->revoke($mcpUserId, $passportClientId);
                McpAuditLog::recordRevocation($mcpUserId, $passportClientId, 'oauth/refresh', (string) Str::uuid(), $e->status, '/access/me');

                return ['valid' => false, 'reason' => 'backend_check_failed', 'status' => $e->status, 'path' => '/access/me'];
            }
        } catch (Throwable) {
            // 接続失敗・タイムアウト等は失効させない。
        }

        return ['valid' => true, 'reason' => 'ok', 'status' => null, 'path' => null];
    }
}
