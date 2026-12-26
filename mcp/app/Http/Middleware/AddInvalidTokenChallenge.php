<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Laravel\Mcp\Server\Middleware\AddWwwAuthenticateHeader;
use Symfony\Component\HttpFoundation\Response;

/**
 * laravel/mcp の AddWwwAuthenticateHeader の拡張(vendorは編集しない。AppServiceProvider でこのクラスに差し替える)。
 *
 * vendor は resource_metadata の付いた401に error="invalid_token" を付けない。ここでは、
 * Authorization: Bearer を送ってきて拒否された401(トークンが無効・期限切れ・失効)にだけ error="invalid_token" を足す
 * (RFC 6750 §3.1)。トークンが無い401には足さない(error は無効なトークンのときだけ)。resource_metadata は vendor の値を維持する。
 * 本文は変えない。vendor のクラスは全体(グローバル)とルートの両方に積まれるため、どちらで呼ばれても同じ変換をする。
 */
class AddInvalidTokenChallenge extends AddWwwAuthenticateHeader
{
    public function handle(Request $request, Closure $next): Response
    {
        // Bearer の有無は内側の処理の前に取る。Passport の TokenGuard は検証に失敗すると Authorization ヘッダーを空にするため。
        $sentBearerToken = $request->bearerToken() !== null;

        $response = parent::handle($request, $next);

        if ($response->getStatusCode() !== 401 || ! $sentBearerToken) {
            return $response;
        }

        $route = $request->route();
        if (! $route instanceof Route || ! in_array(AddWwwAuthenticateHeader::class, app('router')->gatherRouteMiddleware($route), true)) {
            return $response;
        }

        $current = (string) $response->headers->get('WWW-Authenticate');
        if (! str_starts_with($current, 'Bearer ') || str_contains($current, 'error=')) {
            return $response;
        }

        $params = ['realm="mcp"', 'error="invalid_token"'];
        if (preg_match('/resource_metadata="([^"]*)"/', $current, $matches) === 1) {
            $params[] = 'resource_metadata="'.$matches[1].'"';
        }

        $response->headers->set('WWW-Authenticate', 'Bearer '.implode(', ', $params));

        return $response;
    }
}
