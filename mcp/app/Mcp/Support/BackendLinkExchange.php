<?php

namespace App\Mcp\Support;

use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * backendの交換API(POST /integrations/mcp-link/exchange)を呼び、ワンタイムコードを
 * 個人連携トークン等に引き換える(サーバー間通信)。認証は共有シークレット(X-Mcp-Link-Secret)のみ。
 * 平文トークンを含むリクエスト・レスポンスはログに出さない。
 */
class BackendLinkExchange
{
    /**
     * @return array{token: string, integration_id: string, email: string, name: string, granted_scopes: string[]}|null 失敗時はnull
     */
    public function exchange(string $code, string $nonce, ?string $replaceIntegrationId = null): ?array
    {
        $secret = (string) config('mcp.link_shared_secret');
        if ($secret === '') {
            report(new \RuntimeException('MCP_LINK_SHARED_SECRET is not configured.'));

            return null;
        }

        $url = rtrim((string) config('mcp.backend_api_base_url'), '/').'/integrations/mcp-link/exchange';

        try {
            $response = Http::withHeaders(['X-Mcp-Link-Secret' => $secret])
                ->acceptJson()
                ->timeout(10)
                ->post($url, [
                    'code' => $code,
                    'nonce' => $nonce,
                    'replace_integration_id' => $replaceIntegrationId,
                ]);
        } catch (Throwable $e) {
            // 例外メッセージにURL等が含まれても秘密情報(code・nonce・secret)は含まれないが、本文は出さない。
            report(new \RuntimeException('MCP link exchange request failed: '.get_class($e)));

            return null;
        }

        if ($response->failed()) {
            report(new \RuntimeException('MCP link exchange was rejected (HTTP '.$response->status().').'));

            return null;
        }

        $data = $response->json('data');
        if (! is_array($data)
            || ! is_string($data['token'] ?? null) || $data['token'] === ''
            || ! is_string($data['email'] ?? null) || $data['email'] === ''
            || ! is_array($data['granted_scopes'] ?? null)
            || ! isset($data['integration_id'])) {
            report(new \RuntimeException('MCP link exchange returned an unexpected payload.'));

            return null;
        }

        return [
            'token' => $data['token'],
            'integration_id' => (string) $data['integration_id'],
            'email' => $data['email'],
            'name' => (string) ($data['name'] ?? ''),
            'granted_scopes' => array_values(array_map('strval', $data['granted_scopes'])),
        ];
    }
}
