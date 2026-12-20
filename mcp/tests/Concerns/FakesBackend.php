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
        $this->backendRoutes = $replace ? $routes : [...$this->backendRoutes, ...$routes];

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

    /** backendの /access/me(Feature・Permission)。 */
    protected function fakeAccess(array $features = ['attendance', 'attendance.entry', 'attendance.timesheet', 'attendance.clock'], array $permissions = ['attendance.read', 'attendance.update']): void
    {
        $this->fakeBackend(['*/access/me' => Http::response(['features' => $features, 'permissions' => $permissions], 200)]);
    }

    /** @return Collection<int, array{0: Request, 1: mixed}> */
    protected function backendRequests(?string $method = null)
    {
        return Http::recorded()->filter(fn ($pair) => $method === null || strtoupper($method) === $pair[0]->method());
    }
}
