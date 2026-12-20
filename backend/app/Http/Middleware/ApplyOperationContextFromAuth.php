<?php

namespace App\Http\Middleware;

use App\Support\OperationContextHolder;
use App\Support\OperationContextResolver;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 認証後に、認証情報から操作の文脈(連携・端末)を決め直す。SetOperationContextの既定値を上書きする。
 * terminateでクリアする。
 */
class ApplyOperationContextFromAuth
{
    public function __construct(
        private readonly OperationContextHolder $holder,
        private readonly OperationContextResolver $resolver,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->holder->set($this->resolver->resolve($request));

        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        $this->holder->clear();
    }
}
