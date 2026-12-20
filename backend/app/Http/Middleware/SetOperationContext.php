<?php

namespace App\Http\Middleware;

use App\Support\OperationContext;
use App\Support\OperationContextHolder;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * API全体にかかるグローバルミドルウェア(bootstrap/app.php)。認証より前に文脈を`web`で初期化する。
 * 認証後に精緻化するのはApplyOperationContextFromAuthが行う。認証前のHTTP経路(ログイン・SSO・
 * オンボーディング・MCP連携の交換など)は、この既定値のまま`web`として記録される。
 * terminateで必ずクリアし、HTTPの後に直接dispatchされたCommandが文脈を引き継がないようにする。
 */
class SetOperationContext
{
    public function __construct(private readonly OperationContextHolder $holder) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->holder->set(OperationContext::web());

        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        $this->holder->clear();
    }
}
