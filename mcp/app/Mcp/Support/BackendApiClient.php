<?php

namespace App\Mcp\Support;

use App\UseCases\Ports\BackendPort;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * backend/ のLaravel APIへの薄いHTTPクライアント(mcp-server/src/apiClient.tsのPHP版)。
 *
 * docs/25-usecases-integrations-mcp.md「MCPサーバーの責務」: mcp/は勤怠計算ロジックを
 * 一切持たず、backendの個人連携Sanctumトークン(UC-I001)を使って既存のbackend APIを
 * 呼び出すだけのクライアントである。backendのDBには一切アクセスしない。
 *
 * FlowOfficeApiClient(TS版)と異なり、複数の人間ユーザーを同時に捌く必要があるため、
 * トークンはコンストラクタで1回だけ受け取り、呼び出し単位のインスタンスとして使う
 * (BackendSessionが認証ユーザー×現在のクライアントのトークンを解決して注入する)。
 *
 * backendが非2xxを返したら $onFailure(ステータス・呼び先パス・本文)を呼んでから BackendApiException を投げる。
 * 失効するかどうかの判定は呼び出し元(BackendSession::needsRevocation)が行う。
 * 接続失敗・タイムアウトは BackendUnreachableException にする。$probe=true(/access/me等の確認)は
 * 確認用のタイムアウト値を使う(config/mcp.php の backend_probe_*)。
 */
class BackendApiClient implements BackendPort
{
    /** @param  (Closure(int, string, mixed): void)|null  $onFailure */
    public function __construct(
        private readonly string $token,
        private readonly ?Closure $onFailure = null,
        private readonly bool $probe = false,
    ) {}

    public function get(string $path, array $query = []): mixed
    {
        return $this->request('get', $path, ['query' => array_filter($query, fn ($v) => $v !== null)]);
    }

    public function post(string $path, array $body = [], array $headers = []): mixed
    {
        return $this->request('post', $path, ['json' => $body, 'headers' => $headers]);
    }

    public function put(string $path, array $body = [], array $headers = []): mixed
    {
        return $this->request('put', $path, ['json' => $body, 'headers' => $headers]);
    }

    public function delete(string $path, array $body = []): mixed
    {
        return $this->request('delete', $path, ['json' => $body]);
    }

    private function request(string $method, string $path, array $options): mixed
    {
        $baseUrl = rtrim(config('mcp.backend_api_base_url'), '/').'/';
        $url = $baseUrl.ltrim($path, '/');

        [$timeout, $connectTimeout] = $this->probe
            ? [config('mcp.backend_probe_timeout_seconds'), config('mcp.backend_probe_connect_timeout_seconds')]
            : [config('mcp.backend_timeout_seconds'), config('mcp.backend_connect_timeout_seconds')];

        $request = Http::baseUrl($baseUrl)
            ->withToken($this->token)
            ->acceptJson()
            ->withHeaders($options['headers'] ?? [])
            ->timeout((int) $timeout)
            ->connectTimeout((int) $connectTimeout);

        try {
            $response = match ($method) {
                'get' => $request->get($url, $options['query'] ?? []),
                'post' => $request->post($url, $options['json'] ?? []),
                'put' => $request->put($url, $options['json'] ?? []),
                'delete' => $request->send('DELETE', $url, ['json' => $options['json'] ?? []]),
            };
        } catch (ConnectionException $e) {
            throw new BackendUnreachableException(strtoupper($method), $this->probe, $e);
        }

        if ($response->failed()) {
            $body = $response->json();

            if ($this->onFailure !== null) {
                ($this->onFailure)($response->status(), '/'.ltrim($path, '/'), $body);
            }

            // 無効化・ブロック中の連携は専用の例外にする(文言・失効させない扱いはツール側と BackendSession で行う)。
            $stopReason = BackendSession::linkStopReason($response->status(), $body);
            if ($stopReason !== null) {
                throw new BackendLinkStoppedException($stopReason, $response->status(), $body);
            }

            $message = is_array($body) && isset($body['message'])
                ? (string) $body['message']
                : sprintf('flow-office API がエラーを返しました(HTTP %d)', $response->status());

            throw new BackendApiException($message, $response->status(), $body);
        }

        return $response->json();
    }
}
