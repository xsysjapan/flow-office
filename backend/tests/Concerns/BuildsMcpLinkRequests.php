<?php

namespace Tests\Concerns;

use Firebase\JWT\JWT;

/**
 * MCP連携の署名付き`request`(JWT)のテスト補助。claimsはインターフェース契約
 * (docs/changesets/20261220-ai-connector-mcp/spec.md)どおり。
 */
trait BuildsMcpLinkRequests
{
    protected const MCP_REQUEST_KEY = 'test-request-key-0123456789abcdef0123456789';

    protected const MCP_SHARED_SECRET = 'test-shared-secret';

    protected const MCP_CALLBACK = 'https://mcp.example.test/oauth/link/callback';

    protected function configureMcpLink(): void
    {
        // 平文トークンの暗号化(Crypt)に必要。.envの無い環境(CI等)でも動くようテスト用の鍵を使う。
        if (empty(config('app.key'))) {
            config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        }
        config([
            'mcp_link.request_key' => self::MCP_REQUEST_KEY,
            'mcp_link.shared_secret' => self::MCP_SHARED_SECRET,
            'mcp_link.callback_allowed' => [self::MCP_CALLBACK],
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides  claimsの上書き(キーにnullを渡すと除外)
     */
    protected function mcpLinkRequest(array $overrides = [], ?string $key = null, string $alg = 'HS256'): string
    {
        $claims = array_merge([
            'iss' => 'flow-office-mcp',
            'client_id' => 'client-1',
            'client_name' => 'Claude',
            'verified' => true,
            'redirect_host' => 'claude.ai',
            'scopes' => [
                'profile:self:read', 'attendance:self:read', 'attendance:self:clock', 'attendance:self:submit',
                'leave:self:read', 'schedule:self:read',
            ],
            'nonce' => str_repeat('a', 32),
            'callback' => self::MCP_CALLBACK,
            'exp' => time() + 600,
        ], $overrides);
        $claims = array_filter($claims, fn ($value) => $value !== null);

        return JWT::encode($claims, $key ?? self::MCP_REQUEST_KEY, $alg);
    }

    protected function mcpNonce(string $char = 'a'): string
    {
        return str_repeat($char, 32);
    }

    protected function codeFromRedirect(string $redirectUrl): string
    {
        parse_str((string) parse_url($redirectUrl, PHP_URL_QUERY), $query);

        return $query['code'];
    }
}
