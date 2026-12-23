<?php

namespace App\Http\Middleware;

use App\Http\Responses\InternalApiError;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * MCP_ENABLED=false のとき、MCP・OAuthの全エンドポイントを503にする(全体停止スイッチ)。
 * 内部管理API(/internal/*)だけは {message, error_code} の形で返す(docs/changesets/20261224-admin-oauth-client-management R11)。
 */
class EnsureMcpEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('mcp.enabled')) {
            if ($request->is('internal/*')) {
                return InternalApiError::response('The MCP server is disabled.', 'temporarily_unavailable', 503)
                    ->header('Retry-After', '300');
            }

            return response()->json([
                'error' => 'temporarily_unavailable',
                'error_description' => 'The MCP server is disabled.',
            ], 503)->header('Retry-After', '300');
        }

        return $next($request);
    }
}
