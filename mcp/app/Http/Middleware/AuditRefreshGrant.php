<?php

namespace App\Http\Middleware;

use App\Models\McpAuditLog;
use Closure;
use Illuminate\Http\Request;
use Laravel\Passport\Passport;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * /oauth/token の grant_type=refresh_token の結果を監査ログ(mcp_audit_logs・tool_name='oauth/refresh')に残す。
 * 成功(200)は result=success、失敗は result=failed と理由コード・HTTPステータス・OAuthのエラー種別を detail に残す。
 * 理由の区別(再利用・期限切れ・失効・別クライアント・形式不正・連携の行なし・backendの確認で失敗)は
 * BackendCheckedRefreshTokenGrant が属性に残したものを使う。再利用の検知は result='revoked' で記録し、
 * 失効した行数を revoked_rows として detail に残す。
 *
 * 応答(ステータス・本文)は変えない。記録の失敗はリフレッシュを失敗させず report() する。
 * トークン・リフレッシュトークン・client_secret・リクエスト本文は記録しない(client_id と利用者IDだけ)。
 * refresh_token 以外の grant_type(authorization_code)は素通しする。
 */
class AuditRefreshGrant
{
    public const ATTRIBUTE = 'mcp_refresh_outcome';

    /** 使用済みのリフレッシュトークンの再利用(系列を失効した)。 */
    public const REASON_REUSE_DETECTED = 'refresh_token_reuse_detected';

    /** グラントが拒否の理由を残す(同じリクエスト内。複数回の呼び出しは後のものでマージする)。 */
    public static function remember(array $outcome): void
    {
        $current = request()->attributes->get(self::ATTRIBUTE, []);

        request()->attributes->set(self::ATTRIBUTE, [...$current, ...$outcome]);
    }

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->input('grant_type') !== 'refresh_token') {
            return $next($request);
        }

        $response = $next($request);

        try {
            $this->record($request, $response);
        } catch (Throwable $e) {
            report($e);
        }

        return $response;
    }

    private function record(Request $request, Response $response): void
    {
        $clientId = $this->clientId($request);
        $outcome = $request->attributes->get(self::ATTRIBUTE, []);
        $userId = isset($outcome['user_id']) ? (int) $outcome['user_id'] : null;

        if ($response->getStatusCode() === 200) {
            McpAuditLog::recordRefresh(true, $userId, $clientId, 'http=200');

            return;
        }

        $error = $this->oauthError($response);
        $reason = $outcome['reason'] ?? $this->reasonFromError($error, $clientId);

        $detail = array_filter([
            'reason='.$reason,
            'http='.$response->getStatusCode(),
            $error === null ? null : 'error='.$error,
            isset($outcome['revoked_rows']) ? 'revoked_rows='.(int) $outcome['revoked_rows'] : null,
        ]);

        // 再利用の検知は、系列を失効した記録(result='revoked')として残す。
        $isReuse = $reason === self::REASON_REUSE_DETECTED;

        McpAuditLog::recordRefresh(
            false,
            $userId,
            $clientId,
            implode('; ', $detail),
            isset($outcome['status']) ? (int) $outcome['status'] : null,
            $outcome['path'] ?? null,
            $isReuse ? McpAuditLog::RESULT_REVOKED : null,
        );
    }

    /** グラントが理由を残さなかったときの理由コード(エラー種別とクライアントの有無から決める)。 */
    private function reasonFromError(?string $error, ?string $clientId): string
    {
        return match (true) {
            $error === 'invalid_client' => $this->activeClientExists($clientId) ? 'invalid_client_auth_failed' : 'invalid_client_not_found',
            $error === 'invalid_request' && $clientId === null => 'client_id_missing',
            $error === 'invalid_grant' => 'refresh_token_invalid',
            $error !== null => $error,
            default => 'unknown',
        };
    }

    private function activeClientExists(?string $clientId): bool
    {
        if ($clientId === null) {
            return false;
        }

        return Passport::client()->newQuery()->whereKey($clientId)->where('revoked', false)->exists();
    }

    /** 失敗応答のJSONの error(固定の英字コードだけを通す)。 */
    private function oauthError(Response $response): ?string
    {
        $body = json_decode((string) $response->getContent(), true);
        $error = is_array($body) ? ($body['error'] ?? null) : null;

        return is_string($error) && preg_match('/^[a-z_]{1,40}$/', $error) === 1 ? $error : null;
    }

    /** client_id(本文。無ければ Basic 認証のユーザー名)。秘密は読まない。 */
    private function clientId(Request $request): ?string
    {
        $id = $request->input('client_id');
        if (is_int($id)) {
            $id = (string) $id;
        }
        if (is_string($id) && $id !== '') {
            return $id;
        }

        $header = (string) $request->header('Authorization', '');
        if (preg_match('/^Basic\s+(\S+)$/i', $header, $matches) === 1) {
            $decoded = base64_decode($matches[1], true);
            if (is_string($decoded) && str_contains($decoded, ':')) {
                $user = urldecode(explode(':', $decoded, 2)[0]);

                return $user === '' ? null : $user;
            }
        }

        return null;
    }
}
