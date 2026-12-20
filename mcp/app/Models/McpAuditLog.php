<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * MCPツール呼び出しの技術的な監査ログ(mcp_audit_logs)。トークン・入力値の本文は保存しない。
 */
class McpAuditLog extends Model
{
    public const UPDATED_AT = null;

    public const RESULT_SUCCESS = 'success';

    public const RESULT_FORBIDDEN = 'forbidden';

    public const RESULT_INVALID_INPUT = 'invalid_input';

    public const RESULT_BACKEND_ERROR = 'backend_error';

    protected $fillable = [
        'request_id',
        'mcp_user_id',
        'client_id',
        'tool_name',
        'result',
        'protocol_version',
        'client_name',
        'redirect_host',
    ];
}
