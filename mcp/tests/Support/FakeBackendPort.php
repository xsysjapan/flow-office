<?php

namespace Tests\Support;

use App\UseCases\Ports\BackendPort;
use LogicException;
use Throwable;

/**
 * BackendPort のフェイク(ユースケースのテスト用。HTTPもDBも通さない)。
 * 応答は「METHOD /path」のキーで指定する(値は応答データ、または投げる例外)。
 * 呼び出しは $calls に記録する。未登録の呼び出しは LogicException(想定外の呼び出しを見逃さないため)。
 */
final class FakeBackendPort implements BackendPort
{
    /** @var list<array{method: string, path: string, query: array<string, mixed>, body: array<string, mixed>}> */
    public array $calls = [];

    /** @param  array<string, mixed>  $responses  "GET /path" または "POST /path" => 応答データ・Throwable */
    public function __construct(private array $responses = []) {}

    public function respond(string $key, mixed $response): self
    {
        $this->responses[$key] = $response;

        return $this;
    }

    public function get(string $path, array $query = []): mixed
    {
        return $this->call('GET', $path, $query, []);
    }

    public function post(string $path, array $body = []): mixed
    {
        return $this->call('POST', $path, [], $body);
    }

    public function put(string $path, array $body = []): mixed
    {
        return $this->call('PUT', $path, [], $body);
    }

    public function delete(string $path, array $body = []): mixed
    {
        return $this->call('DELETE', $path, [], $body);
    }

    /** @return list<array{method: string, path: string, query: array<string, mixed>, body: array<string, mixed>}> */
    public function callsTo(string $method, string $path): array
    {
        return array_values(array_filter(
            $this->calls,
            fn (array $call) => $call['method'] === $method && $call['path'] === $path,
        ));
    }

    private function call(string $method, string $path, array $query, array $body): mixed
    {
        $this->calls[] = ['method' => $method, 'path' => $path, 'query' => $query, 'body' => $body];

        $key = $method.' '.$path;
        if (! array_key_exists($key, $this->responses)) {
            throw new LogicException("FakeBackendPort: 応答が定義されていない呼び出し: {$key}");
        }

        $response = $this->responses[$key];
        if ($response instanceof Throwable) {
            throw $response;
        }

        return $response;
    }
}
