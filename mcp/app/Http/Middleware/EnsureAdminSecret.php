<?php

namespace App\Http\Middleware;

use App\Http\Responses\InternalApiError;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 内部管理API(/internal/clients)の共有シークレット認証(ヘッダ X-Mcp-Admin-Secret)。
 * - MCP_ADMIN_SHARED_SECRET が未設定 → 404(admin_api_disabled。API自体が無効)
 * - ヘッダの欠落・不一致 → 401(unauthorized)。比較は hash_equals(定数時間)
 * 値はログ・例外メッセージに出さない。
 */
class EnsureAdminSecret
{
    public const HEADER = 'X-Mcp-Admin-Secret';

    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('mcp.admin_shared_secret', '');
        if ($expected === '') {
            return InternalApiError::response('Not found.', 'admin_api_disabled', 404);
        }

        $given = $request->header(self::HEADER);
        if (! is_string($given) || ! hash_equals($expected, $given)) {
            return InternalApiError::response('Unauthorized.', 'unauthorized', 401);
        }

        return $next($request);
    }
}
