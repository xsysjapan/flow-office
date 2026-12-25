<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\Http;

/**
 * Http::fake で受けた backend/ への呼び出し(/api 配下のみ。失効通知と /access/me の確認は除く)を、テストで比べやすい形で返す。
 */
trait RecordsBackendCalls
{
    /**
     * @return list<array{method: string, path: string, query: array<string, mixed>, body: array<string, mixed>}> path は /api を除いたパス(例: /attendance-punches)
     */
    protected function backendCalls(): array
    {
        $calls = [];
        foreach (Http::recorded() as [$request]) {
            $url = parse_url($request->url());
            $path = (string) ($url['path'] ?? '');
            // /access/me は呼び出し前の Feature・許可の確認(全ツール共通)なので、ツールの呼び出しとしては数えない。
            if (! str_starts_with($path, '/api/') || $path === '/api/access/me') {
                continue;
            }
            parse_str((string) ($url['query'] ?? ''), $query);
            $calls[] = [
                'method' => $request->method(),
                'path' => substr($path, strlen('/api')),
                'query' => $query,
                'body' => $request->data(),
            ];
        }

        return $calls;
    }

    /** @return list<array{method: string, path: string, query: array<string, mixed>, body: array<string, mixed>}> */
    protected function backendCallsTo(string $method, string $path): array
    {
        return array_values(array_filter(
            $this->backendCalls(),
            fn (array $call) => $call['method'] === $method && $call['path'] === $path,
        ));
    }
}
