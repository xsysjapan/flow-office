<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * MCP_ENABLED=false のとき、MCP・OAuthの全エンドポイントを503にする(全体停止スイッチ)。
 */
class EnsureMcpEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('mcp.enabled')) {
            return response()->json([
                'error' => 'temporarily_unavailable',
                'error_description' => 'The MCP server is disabled.',
            ], 503)->header('Retry-After', '300');
        }

        return $next($request);
    }
}
