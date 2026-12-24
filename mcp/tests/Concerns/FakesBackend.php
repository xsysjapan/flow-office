<?php

namespace Tests\Concerns;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * backend/ のAPI(と交換API)を Http::fake でモックする。Http::fake は最初に登録したスタブが常に優先されるため、
 * 応答はプロパティに持ち、fakeBackend() を呼ぶたびに差し替えられるようにする(テスト中にbackendの挙動を変えたいとき)。
 */
trait FakesBackend
{
    /** @var array<string, mixed> URLのパターン(Str::is) => 応答(Http::response または Closure(Request)) */
    private array $backendRoutes = [];

    private bool $backendFaked = false;

    /**
     * @param  array<string, mixed>  $routes  追加・上書きする応答。他のパターンは維持される
     */
    protected function fakeBackend(array $routes, bool $replace = false): void
    {
        // 失効通知の送信先(レスポンス後に送られる)の既定応答。初回のみ入れ、テストが上書きできる。
        $defaults = $this->backendFaked ? [] : ['*/integrations/mcp-link/revoke' => Http::response(null, 204)];

        $this->backendRoutes = $replace ? [...$defaults, ...$routes] : [...$this->backendRoutes, ...$defaults, ...$routes];

        if (! $this->backendFaked) {
            $this->backendFaked = true;
            Http::fake(function (Request $request) {
                foreach ($this->backendRoutes as $pattern => $response) {
                    if (Str::is($pattern, $request->url())) {
                        return $response instanceof \Closure ? $response($request) : $response;
                    }
                }

                return Http::response(['message' => 'unexpected request: '.$request->method().' '.$request->url()], 500);
            });
        }
    }

    /**
     * backendの /access/me(Feature・Permission・token_scopes)。
     *
     * token_scopes は $tokenScopes、無ければ actingAsLinkedUser で与えた許可範囲、それも無ければ全スコープ。
     * 応答は呼ばれたときに決まるので、テスト中に fakeAccess を呼び直すと許可範囲の変更(縮小・拡大)を再現できる。
     *
     * @param  string[]|null  $tokenScopes
     */
    protected function fakeAccess(array $features = ['attendance', 'attendance.entry', 'attendance.timesheet', 'attendance.clock', 'paid_leave.requests', 'workflow.requests'], array $permissions = ['attendance.read', 'attendance.update', 'approval.execute'], ?array $tokenScopes = null): void
    {
        $this->fakeBackend(['*/access/me' => function () use ($features, $permissions, $tokenScopes) {
            return Http::response([
                'features' => $features,
                'permissions' => $permissions,
                'token_scopes' => $tokenScopes ?? $this->linkedTokenScopes ?? array_keys(config('mcp.scopes')),
            ], 200);
        }]);
    }

    /** @return Collection<int, array{0: Request, 1: mixed}> */
    protected function backendRequests(?string $method = null)
    {
        return Http::recorded()->filter(fn ($pair) => $method === null || strtoupper($method) === $pair[0]->method());
    }
}
