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
 * 403(機能停止・権限不足のルート)・5xx・タイムアウトに加え、無効化中の403(integration_disabled)・
 * ブロック中の403(client_blocked)も失効条件を満たさないため valid=true(リフレッシュを通す。次のツール呼び出し時に再確認される。
 * 利用者の有効化・管理者の解除で、同じ連携のまま使える)。
 */
class BackendLinkChecker
{
    public function __construct(private readonly TokenRevoker $revoker) {}

    /**
     * @return array{valid: bool, reason: string, status: ?int, path: ?string, refresh_token_policy: ?string}
     *                                                                       reason は ok・backend_link_missing(連携の行なし)・backend_check_failed(backendの確認で失効条件)。
     *                                                                       refresh_token_policy は /access/me の応答の値を写す('reuse'|'rotate'|null)。
     *                                                                       無効化・ブロック中の403(integration_disabled・client_blocked)は本文の値を写す。
     *                                                                       'reuse' 以外(不明な文字列を含む)は rotate(安全側)。項目が無い・確認できないときは null。
     */
    public function check(int $mcpUserId, string $passportClientId): array
    {
        $link = McpUserBackendToken::query()
            ->where('mcp_user_id', $mcpUserId)
            ->where('passport_client_id', $passportClientId)
            ->first();

        if ($link === null) {
            return ['valid' => false, 'reason' => 'backend_link_missing', 'status' => null, 'path' => null, 'refresh_token_policy' => null];
        }

        try {
            $me = (new BackendApiClient($link->getPlainToken(), null, true))->get('/access/me');
        } catch (BackendApiException $e) {
            if (BackendSession::needsRevocation($e->status, '/access/me', $e->body)) {
                $this->revoker->revoke($mcpUserId, $passportClientId);
                McpAuditLog::recordRevocation($mcpUserId, $passportClientId, 'oauth/refresh', (string) Str::uuid(), $e->status, '/access/me');

                return ['valid' => false, 'reason' => 'backend_check_failed', 'status' => $e->status, 'path' => '/access/me', 'refresh_token_policy' => null];
            }

            // 無効化・ブロック中の403は、本文のトップレベルの refresh_token_policy を読む(リフレッシュトークンの更新方式は連携の停止と無関係に決まる)。
            // それ以外の403・5xx・タイムアウトは確認できないため null。
            $policy = BackendSession::linkStopReason($e->status, $e->body) !== null ? $this->policyOf($e->body) : null;

            return ['valid' => true, 'reason' => 'ok', 'status' => null, 'path' => null, 'refresh_token_policy' => $policy];
        } catch (Throwable) {
            // 接続失敗・タイムアウト等は失効させない。
            return ['valid' => true, 'reason' => 'ok', 'status' => null, 'path' => null, 'refresh_token_policy' => null];
        }

        return ['valid' => true, 'reason' => 'ok', 'status' => null, 'path' => null, 'refresh_token_policy' => $this->policyOf($me)];
    }

    /**
     * /access/me の refresh_token_policy を正規化する。'reuse' だけを reuse とし、それ以外の値は rotate(安全側)。
     * 項目が無い・null・応答が配列でない場合は null(確認できない)。
     */
    private function policyOf(mixed $me): ?string
    {
        if (! is_array($me) || ! array_key_exists('refresh_token_policy', $me) || $me['refresh_token_policy'] === null) {
            return null;
        }

        return $me['refresh_token_policy'] === 'reuse' ? 'reuse' : 'rotate';
    }
}
