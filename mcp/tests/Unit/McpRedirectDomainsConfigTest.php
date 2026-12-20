<?php

namespace Tests\Unit;

use Tests\TestCase;

/**
 * config/mcp.php の redirect_domains の解釈を直接確かめる。
 * 未設定(null)は既定の4オリジン、設定されていればその値だけ(空文字は許可なし)。
 */
class McpRedirectDomainsConfigTest extends TestCase
{
    private const DEFAULT_ORIGINS = [
        'https://claude.ai',
        'https://claude.com',
        'https://chatgpt.com',
        'https://agent.meta.ai',
    ];

    /** MCP_REDIRECT_DOMAINS を $value にして config ファイルを読み直す。null は未設定。 */
    private function redirectDomainsWith(?string $value): array
    {
        $originalGetenv = getenv('MCP_REDIRECT_DOMAINS');
        $originalEnv = $_ENV['MCP_REDIRECT_DOMAINS'] ?? null;
        $originalServer = $_SERVER['MCP_REDIRECT_DOMAINS'] ?? null;

        try {
            if ($value === null) {
                putenv('MCP_REDIRECT_DOMAINS');
                unset($_ENV['MCP_REDIRECT_DOMAINS'], $_SERVER['MCP_REDIRECT_DOMAINS']);
            } else {
                putenv("MCP_REDIRECT_DOMAINS=$value");
                $_ENV['MCP_REDIRECT_DOMAINS'] = $value;
                $_SERVER['MCP_REDIRECT_DOMAINS'] = $value;
            }

            $config = require base_path('config/mcp.php');

            return $config['redirect_domains'];
        } finally {
            if ($originalGetenv === false) {
                putenv('MCP_REDIRECT_DOMAINS');
            } else {
                putenv("MCP_REDIRECT_DOMAINS=$originalGetenv");
            }
            if ($originalEnv === null) {
                unset($_ENV['MCP_REDIRECT_DOMAINS']);
            } else {
                $_ENV['MCP_REDIRECT_DOMAINS'] = $originalEnv;
            }
            if ($originalServer === null) {
                unset($_SERVER['MCP_REDIRECT_DOMAINS']);
            } else {
                $_SERVER['MCP_REDIRECT_DOMAINS'] = $originalServer;
            }
        }
    }

    public function test_unset_uses_the_four_default_origins(): void
    {
        $this->assertSame(self::DEFAULT_ORIGINS, $this->redirectDomainsWith(null));
    }

    public function test_empty_string_allows_no_origin(): void
    {
        $this->assertSame([], $this->redirectDomainsWith(''));
    }

    public function test_a_configured_value_replaces_the_defaults(): void
    {
        $domains = $this->redirectDomainsWith('https://muse.example');

        $this->assertSame(['https://muse.example'], $domains);
        $this->assertNotContains('https://claude.ai', $domains);
    }

    public function test_comma_separated_values_are_trimmed_and_empty_items_are_dropped(): void
    {
        $this->assertSame(
            ['https://claude.ai', 'https://agent.meta.ai'],
            $this->redirectDomainsWith(' https://claude.ai , ,https://agent.meta.ai ')
        );
    }

    public function test_defaults_never_contain_a_wildcard_and_are_https(): void
    {
        foreach (self::DEFAULT_ORIGINS as $origin) {
            $this->assertNotSame('*', $origin);
            $this->assertStringStartsWith('https://', $origin);
            $this->assertStringNotContainsString('/', substr($origin, strlen('https://')));
        }
        $this->assertNotContains('*', $this->redirectDomainsWith(null));
    }
}
