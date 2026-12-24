<?php

namespace App\UseCases\Ports;

use App\Mcp\Support\BackendApiException;

/**
 * backend/ のAPIを呼び出す窓口(ユースケースが依存するポート)。実装は呼び出し単位の
 * BackendApiClient(認証ユーザーの個人連携トークンを持つ)。失敗は BackendApiException を投げる。
 */
interface BackendPort
{
    /**
     * @param  array<string, mixed>  $query
     *
     * @throws BackendApiException
     */
    public function get(string $path, array $query = []): mixed;

    /**
     * @param  array<string, mixed>  $body
     *
     * @throws BackendApiException
     */
    public function post(string $path, array $body = []): mixed;

    /**
     * @param  array<string, mixed>  $body
     *
     * @throws BackendApiException
     */
    public function put(string $path, array $body = []): mixed;

    /**
     * @param  array<string, mixed>  $body
     *
     * @throws BackendApiException
     */
    public function delete(string $path, array $body = []): mixed;
}
