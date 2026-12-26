<?php

namespace App\Http\Middleware;

use App\Models\McpAuditLog;
use App\Models\OauthRefreshAttempt;
use Carbon\Carbon;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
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
 * 同じリクエストについて、詳細な1行を oauth_refresh_attempts にも残す(調査用・docs/changesets/20261227-refresh-attempt-log)。
 * 受信時刻は handle の先頭、完了時刻は応答の後。request_id は mcp_audit_logs と同じ値を使う。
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
        $receivedAt = microtime(true);

        if ($request->input('grant_type') !== 'refresh_token') {
            return $next($request);
        }

        $requestId = (string) Str::uuid();

        $response = $next($request);

        $finishedAt = microtime(true);

        $verdict = null;
        try {
            $verdict = $this->record($request, $response, $requestId);
        } catch (Throwable $e) {
            report($e);
        }

        if ($verdict !== null) {
            try {
                $this->recordAttempt($request, $response, $requestId, $receivedAt, $finishedAt, $verdict);
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $response;
    }

    /**
     * mcp_audit_logs の1行を記録し、詳細の記録に使う結果(result・reason・client_id・user_id)を返す。
     *
     * @return array{result: string, reason: ?string, client_id: ?string, user_id: ?int}
     */
    private function record(Request $request, Response $response, string $requestId): array
    {
        $clientId = $this->clientId($request);
        $outcome = $request->attributes->get(self::ATTRIBUTE, []);
        $userId = isset($outcome['user_id']) ? (int) $outcome['user_id'] : null;

        if ($response->getStatusCode() === 200) {
            McpAuditLog::recordRefresh(true, $userId, $clientId, 'http=200', requestId: $requestId);

            return ['result' => McpAuditLog::RESULT_SUCCESS, 'reason' => null, 'client_id' => $clientId, 'user_id' => $userId];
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
        $result = $isReuse ? McpAuditLog::RESULT_REVOKED : McpAuditLog::RESULT_FAILED;

        McpAuditLog::recordRefresh(
            false,
            $userId,
            $clientId,
            implode('; ', $detail),
            isset($outcome['status']) ? (int) $outcome['status'] : null,
            $outcome['path'] ?? null,
            $isReuse ? McpAuditLog::RESULT_REVOKED : null,
            requestId: $requestId,
        );

        return ['result' => $result, 'reason' => $reason, 'client_id' => $clientId, 'user_id' => $userId];
    }

    /**
     * 詳細の1行(oauth_refresh_attempts)。値はリクエストの項目とグラントが残した属性だけから作る(秘密は含めない)。
     *
     * @param  array{result: string, reason: ?string, client_id: ?string, user_id: ?int}  $verdict
     */
    private function recordAttempt(Request $request, Response $response, string $requestId, float $receivedAt, float $finishedAt, array $verdict): void
    {
        $outcome = $request->attributes->get(self::ATTRIBUTE, []);

        OauthRefreshAttempt::query()->create([
            'request_id' => $requestId,
            'received_at' => $this->stamp($receivedAt),
            'finished_at' => $this->stamp($finishedAt),
            'duration_ms' => (int) round(($finishedAt - $receivedAt) * 1000),
            'backend_check_ms' => $outcome['backend_check_ms'] ?? null,
            'outcome' => $verdict['result'],
            'reason' => $verdict['reason'],
            'http_status' => $response->getStatusCode(),
            'client_id' => $this->short($verdict['client_id'], 64),
            'mcp_user_id' => $verdict['user_id'],
            'family_id' => $outcome['family_id'] ?? null,
            'generation' => $outcome['generation'] ?? null,
            'token_ref' => $outcome['token_ref'] ?? null,
            'new_token_ref' => $outcome['new_token_ref'] ?? null,
            'presented_state' => $outcome['presented_state'] ?? null,
            'seconds_since_used' => $outcome['seconds_since_used'] ?? null,
            'inflight_same_token' => $outcome['inflight_same_token'] ?? null,
            // 接続元(ソケット)のアドレス。X-Forwarded-For は forwarded_for に別に残す(信頼するプロキシの設定に依らない)。
            'remote_ip' => $this->short($request->server('REMOTE_ADDR'), 45),
            'forwarded_for' => $this->forwardedFor($request),
            'user_agent' => $this->short($request->header('User-Agent'), 255),
            'http_protocol' => $this->short($request->server('SERVER_PROTOCOL'), 16),
            'connection_header' => $this->short($request->header('Connection'), 64),
            'content_length' => $this->contentLength($request),
        ]);
    }

    /** 受信・完了の時刻(datetime(3) に合わせてミリ秒まで)。 */
    private function stamp(float $time): string
    {
        return Carbon::createFromTimestamp($time, config('app.timezone'))->format('Y-m-d H:i:s.v');
    }

    /** X-Forwarded-For の先頭の1つ。 */
    private function forwardedFor(Request $request): ?string
    {
        $value = $request->header('X-Forwarded-For');
        if (! is_string($value) || $value === '') {
            return null;
        }

        return $this->short(trim(explode(',', $value)[0]), 255);
    }

    private function contentLength(Request $request): ?int
    {
        $value = $request->header('Content-Length');

        return is_string($value) && ctype_digit($value) ? (int) $value : null;
    }

    private function short(mixed $value, int $max): ?string
    {
        return is_string($value) && $value !== '' ? mb_substr($value, 0, $max) : null;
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
