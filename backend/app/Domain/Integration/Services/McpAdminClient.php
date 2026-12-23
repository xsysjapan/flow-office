<?php

namespace App\Domain\Integration\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * mcpの内部管理API(`/internal/clients`。共有シークレット`X-Mcp-Admin-Secret`で認証)を呼ぶクライアント。
 * OAuth2クライアントの正はmcp側(Passport)。backendはmcpのDBを読まない(docs/changesets/20261224-admin-oauth-client-management 決定1)。
 *
 * 失敗は全て`McpAdminException`(422)にする。例外・メッセージにヘッダ・シークレット・応答本文を出さない。
 * 機密クライアントのシークレットは登録の応答にだけ現れ、ここではログ・例外に残さない。
 */
class McpAdminClient
{
    private const PATH = '/internal/clients';

    private const UNAVAILABLE_MESSAGE = 'OAuthアプリの管理サーバー(MCP)に接続できませんでした。';

    /**
     * @return array<int, array<string, mixed>> mcpのクライアント一覧(`data`)
     */
    public function list(): array
    {
        $response = $this->send(fn (PendingRequest $http, string $url) => $http->get($url));

        return $this->dataOf($response);
    }

    /**
     * 登録する。公開クライアントは`client_secret`がnull、機密は1回だけ返る値。
     *
     * @param  array<int, string>  $redirectUris
     * @return array<string, mixed> mcpの応答(201)のクライアント1件(`client_secret`を含み得る)
     */
    public function create(string $name, array $redirectUris, bool $isConfidential): array
    {
        $response = $this->send(fn (PendingRequest $http, string $url) => $http->post($url, [
            'name' => $name,
            'redirect_uris' => $redirectUris,
            'is_confidential' => $isConfidential,
        ]));

        if ($response->status() !== 201) {
            throw $this->rejected($response);
        }

        return (array) $response->json();
    }

    /**
     * 名前とredirect URIを変える。存在しなければ`errorCode`=`client_not_found`、DCR由来などで編集できなければ`client_not_editable`。
     *
     * @param  array<int, string>  $redirectUris
     * @return array<string, mixed>
     */
    public function update(string $clientId, string $name, array $redirectUris): array
    {
        $response = $this->send(fn (PendingRequest $http, string $url) => $http->patch(
            $url.'/'.rawurlencode($clientId),
            ['name' => $name, 'redirect_uris' => $redirectUris],
        ));

        if (! $response->successful()) {
            throw $this->rejected($response);
        }

        return (array) $response->json();
    }

    /**
     * 削除する(冪等。存在しなくても204)。
     */
    public function delete(string $clientId): void
    {
        $response = $this->send(fn (PendingRequest $http, string $url) => $http->delete($url.'/'.rawurlencode($clientId)));

        if (! $response->successful()) {
            throw $this->rejected($response);
        }
    }

    /**
     * @param  callable(PendingRequest, string): Response  $call
     */
    private function send(callable $call): Response
    {
        $baseUrl = $this->baseUrl();
        $secret = (string) config('mcp_admin.shared_secret', '');
        if ($baseUrl === '' || $secret === '') {
            throw new McpAdminException('MCPが設定されていません', McpAdminException::NOT_CONFIGURED);
        }

        $http = Http::withHeaders(['X-Mcp-Admin-Secret' => $secret])
            ->acceptJson()
            ->connectTimeout((int) config('mcp_admin.connect_timeout_seconds', 3))
            ->timeout((int) config('mcp_admin.timeout_seconds', 10));

        try {
            return $call($http, $baseUrl.self::PATH);
        } catch (ConnectionException) {
            // 到達不能・タイムアウト。例外メッセージには接続先・ヘッダを含めない。
            throw new McpAdminException(self::UNAVAILABLE_MESSAGE, McpAdminException::UNAVAILABLE);
        }
    }

    private function baseUrl(): string
    {
        return rtrim(trim((string) config('mcp_admin.base_url', '')), '/');
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function dataOf(Response $response): array
    {
        if (! $response->successful()) {
            throw $this->rejected($response);
        }

        return array_values((array) ($response->json('data') ?? []));
    }

    /**
     * mcpの非2xxを例外にする。mcpの`error_code`だけを読み、本文は残さない。
     */
    private function rejected(Response $response): McpAdminException
    {
        $errorCode = $response->json('error_code');
        $errorCode = is_string($errorCode) ? $errorCode : null;

        if ($errorCode === 'client_not_editable') {
            return new McpAdminException('このアプリは編集できません(MCPの自動登録によるアプリです)。', $errorCode);
        }

        return new McpAdminException(self::UNAVAILABLE_MESSAGE, $errorCode ?? McpAdminException::UNAVAILABLE);
    }
}
