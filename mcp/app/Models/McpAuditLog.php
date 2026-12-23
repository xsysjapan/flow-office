<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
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
