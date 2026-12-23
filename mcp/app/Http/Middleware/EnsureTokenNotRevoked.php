<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * ツール実行中にbackendが失効条件(401、または403+account_inactive、または/access/meの403)を返し、Passportトークンを
 * 失効した場合(BackendSession::revokeIfBackendRejected)、
 * レスポンスを401(invalid_token)に差し替える。laravel/mcp の AddWwwAuthenticateHeader より内側に置くことで、
 * WWW-Authenticateヘッダー(resource_metadata)も付く。クライアントはリフレッシュを試み、失効済みのため
 * 再認可(承認ページ)に進む。
 */
class EnsureTokenNotRevoked
{
    public const ATTRIBUTE = 'mcp_token_revoked';

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($request->attributes->get(self::ATTRIBUTE) === true) {
            return response()->json([
                'error' => 'invalid_token',
                'error_description' => 'The flow-office integration is no longer active. Please reconnect.',
            ], 401);
        }

        return $response;
    }
}
