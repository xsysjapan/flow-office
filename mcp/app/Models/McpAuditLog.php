<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Throwable;

/**
 * MCPツール呼び出しの技術的な監査ログ(mcp_audit_logs)。トークン・入力値の本文は保存しない。
 *
 * result='revoked' は、backendの拒否によりPassportトークンを失効した記録(1リクエストにつき最大1行)。
 * backend_status・backend_path は、拒否・失敗したbackend呼び出しのHTTPステータスと正規化したパス。
 */
class McpAuditLog extends Model
{
    public const UPDATED_AT = null;

    public const RESULT_SUCCESS = 'success';

    public const RESULT_FORBIDDEN = 'forbidden';

    public const RESULT_INVALID_INPUT = 'invalid_input';

    public const RESULT_BACKEND_ERROR = 'backend_error';

    public const RESULT_REVOKED = 'revoked';

    /** リフレッシュ(oauth/refresh)の失敗。成功は RESULT_SUCCESS。 */
    public const RESULT_FAILED = 'failed';

    /** リフレッシュ(/oauth/token の grant_type=refresh_token)の結果。理由コードは detail に残す。 */
    public const TOOL_OAUTH_REFRESH = 'oauth/refresh';

    /** 管理APIのOAuthクライアント操作(成功時のみ。detail はクライアント名)。 */
    public const TOOL_OAUTH_CLIENT_REGISTERED = 'oauth/client_registered';

    public const TOOL_OAUTH_CLIENT_UPDATED = 'oauth/client_updated';

    public const TOOL_OAUTH_CLIENT_DELETED = 'oauth/client_deleted';

    /** resource 検査(App\OAuth\ResourceIndicatorValidator)の記録。result は match または mismatch。 */
    public const TOOL_OAUTH_RESOURCE = 'oauth/resource';

    protected $fillable = [
        'request_id',
        'mcp_user_id',
        'client_id',
        'tool_name',
        'result',
        'protocol_version',
        'client_name',
        'redirect_host',
        'backend_status',
        'backend_path',
        'detail',
    ];

    private const UUID_PATTERN = '/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/';

    /**
     * backendのパスを監査用に正規化する: クエリ文字列・フラグメントを除き、`/` 区切りの各セグメントが
     * 数字のみ、またはUUIDなら `{id}` に置き換える。年月・日付(2026-12・2026-12-22)はそのまま残す。
     * 255文字で切る。
     */
    public static function normalizeBackendPath(?string $path): ?string
    {
        if ($path === null) {
            return null;
        }

        $path = explode('#', explode('?', $path, 2)[0], 2)[0];
        $path = '/'.ltrim($path, '/');

        $segments = array_map(
            fn (string $segment): string => (ctype_digit($segment) || preg_match(self::UUID_PATTERN, $segment) === 1) ? '{id}' : $segment,
            explode('/', $path),
        );

        return mb_substr(implode('/', $segments), 0, 255);
    }

    /**
     * resource 検査の記録(tool_name='oauth/resource')。detail は受信した resource の値(制御文字除去・255文字まで)。
     * トークン・コード・クエリ全体は記録しない。監査の失敗で呼び出し元の処理を止めないよう、例外は握りつぶす。
     */
    public static function recordResource(string $result, ?string $clientId, string $receivedValue): void
    {
        try {
            $value = preg_replace('/[\x00-\x1F\x7F]/', '', mb_scrub($receivedValue, 'UTF-8')) ?? '';

            self::query()->create([
                'request_id' => (string) Str::uuid(),
                'client_id' => $clientId === null ? null : mb_substr($clientId, 0, 64),
                'tool_name' => self::TOOL_OAUTH_RESOURCE,
                'result' => $result,
                'detail' => mb_substr($value, 0, 255),
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * 管理APIのOAuthクライアント操作の記録(成功時のみ)。client_id と名前(detail・255文字まで)だけを残す。
     * シークレット・リクエスト本文・redirect URIは記録しない。操作者も残さない(backendの stored_events が正)。
     * 監査の失敗で呼び出し元の処理を止めないよう、例外は握りつぶす。
     */
    public static function recordClientOperation(string $toolName, string $clientId, string $clientName): void
    {
        try {
            self::query()->create([
                'request_id' => (string) Str::uuid(),
                'client_id' => mb_substr($clientId, 0, 64),
                'tool_name' => $toolName,
                'result' => self::RESULT_SUCCESS,
                'detail' => mb_substr($clientName, 0, 255),
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * リフレッシュの結果の記録(tool_name='oauth/refresh')。成功・失敗とも1行。
     * detail は理由コード・HTTPステータス・OAuthのエラー種別(呼び出し元で組み立てる)。トークン・秘密・リクエスト本文は渡さない。
     * backend_status・backend_path は、連携の確認(BackendLinkChecker)で失敗したときだけ入る。
     * $resultOverride は、失敗のうち系列の失効を伴うもの(再利用の検知=revoked)に使う。
     * 監査の失敗でリフレッシュ(応答)を変えないよう、例外は握りつぶす。
     */
    public static function recordRefresh(
        bool $success,
        ?int $mcpUserId,
        ?string $clientId,
        string $detail,
        ?int $backendStatus = null,
        ?string $backendPath = null,
        ?string $resultOverride = null,
        ?string $requestId = null,
    ): void {
        try {
            self::query()->create([
                'request_id' => $requestId ?? (string) Str::uuid(),
                'mcp_user_id' => $mcpUserId,
                'client_id' => $clientId === null ? null : mb_substr($clientId, 0, 64),
                'tool_name' => self::TOOL_OAUTH_REFRESH,
                'result' => $resultOverride ?? ($success ? self::RESULT_SUCCESS : self::RESULT_FAILED),
                'backend_status' => $backendStatus,
                'backend_path' => self::normalizeBackendPath($backendPath),
                'detail' => mb_substr($detail, 0, 255),
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * 失効の記録(result='revoked')。監査の失敗で呼び出し元の処理を止めないよう、例外は握りつぶす。
     */
    public static function recordRevocation(
        ?int $mcpUserId,
        ?string $clientId,
        string $toolName,
        string $requestId,
        ?int $backendStatus,
        ?string $backendPath,
    ): void {
        try {
            self::query()->create([
                'request_id' => $requestId,
                'mcp_user_id' => $mcpUserId,
                'client_id' => $clientId,
                'tool_name' => $toolName,
                'result' => self::RESULT_REVOKED,
                'backend_status' => $backendStatus,
                'backend_path' => self::normalizeBackendPath($backendPath),
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
