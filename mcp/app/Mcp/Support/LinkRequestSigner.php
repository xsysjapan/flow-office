<?php

namespace App\Mcp\Support;

use App\Models\McpClient;
use Firebase\JWT\JWT;
use RuntimeException;

/**
 * 承認ページ(backendのフロントエンド /mcp-link)へ渡す署名付きrequestを作る(JWT HS256)。
 * 契約: docs/changesets/20261220-ai-connector-mcp/spec.md「インターフェース契約」。
 * 鍵 MCP_LINK_REQUEST_KEY はbackendと共通で、X-Mcp-Link-Secret(MCP_LINK_SHARED_SECRET)とは別の値にする。
 */
class LinkRequestSigner
{
    public const ISSUER = 'flow-office-mcp';

    public function frontendUrl(AuthorizeIntent $intent, string $nonce, string $callbackUrl): string
    {
        $key = (string) config('mcp.link_request_key');
        if ($key === '') {
            throw new RuntimeException('MCP_LINK_REQUEST_KEY is not configured.');
        }

        /** @var McpClient $client */
        $client = $intent->client;
        $scopes = array_map('strval', array_keys(config('mcp.scopes', [])));

        $jwt = JWT::encode([
            'iss' => self::ISSUER,
            'client_id' => (string) $client->getKey(),
            'client_name' => (string) $client->name,
            'verified' => $client->verified(),
            'redirect_host' => $intent->redirectHost(),
            'redirect_uris' => array_values(array_map('strval', (array) $client->redirect_uris)),
            'scopes' => $scopes,
            'nonce' => $nonce,
            'callback' => $callbackUrl,
            'exp' => now()->addMinutes((int) config('mcp.link_request_ttl_minutes', 10))->getTimestamp(),
        ], $key, 'HS256');

        $base = (string) config('mcp.frontend_link_url');

        return $base.(str_contains($base, '?') ? '&' : '?').http_build_query(['request' => $jwt]);
    }
}
