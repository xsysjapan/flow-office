<?php

namespace App\Http\Controllers\OAuth;

use App\Mcp\Support\LinkSession;
use Illuminate\Http\Request;
use Laravel\Passport\Contracts\AuthorizationViewResponse;
use Laravel\Passport\Http\Controllers\AuthorizationController as PassportAuthorizationController;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * 標準の GET /oauth/authorize(Passport)。毎回の認可で必ずbackendの承認ページを通すため、
 * 次の2点だけを加える。
 *
 * 1. 承認ページを通った1回限りのフラグが無いログイン済みセッションは、ゲストとして扱う
 *    (→ Passport標準で `login` ルートへ。承認ページを通らない同意の使い回しを防ぐ)。
 * 2. フラグがあった認可は、コード発行・エラーのどちらでもフラグを消し、Webセッションを破棄する
 *    (logout + invalidate)。次の認可は再び承認ページから始まる。
 */
class AuthorizationController extends PassportAuthorizationController
{
    public function authorize(
        ServerRequestInterface $psrRequest,
        Request $request,
        ResponseInterface $psrResponse,
        AuthorizationViewResponse $viewResponse
    ): Response|AuthorizationViewResponse {
        $link = app(LinkSession::class);
        $consented = $link->hasConsent();

        if (! $consented && $this->guard->check()) {
            $this->guard->logout();
        }

        try {
            return parent::authorize($psrRequest, $request, $psrResponse, $viewResponse);
        } finally {
            if ($consented) {
                $link->clearPending();
                $this->guard->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }
        }
    }
}
