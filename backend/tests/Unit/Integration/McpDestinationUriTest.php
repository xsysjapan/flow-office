<?php

namespace Tests\Unit\Integration;

use App\Domain\Integration\Support\McpDestinationUri;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * 接続先(リダイレクトURI)の正規化・検証・キー(docs/changesets/20261227-trusted-destination 決定1・決定8)。
 */
class McpDestinationUriTest extends TestCase
{
    private const MUSE = 'https://agent.meta.ai/api/hatch/oauth/callback';

    public function test_normalization_trims_and_lowercases_only_the_scheme_and_host(): void
    {
        $this->assertSame(self::MUSE, McpDestinationUri::normalize('  HTTPS://Agent.Meta.AI/api/hatch/oauth/callback  '));
    }

    public function test_the_path_case_port_and_trailing_slash_are_kept_as_they_are(): void
    {
        $this->assertSame('https://example.test:8443/Callback/', McpDestinationUri::normalize('https://EXAMPLE.test:8443/Callback/'));
        $this->assertNotSame(McpDestinationUri::normalize('https://example.test/cb'), McpDestinationUri::normalize('https://example.test/cb/'));
        $this->assertNotSame(McpDestinationUri::normalize('https://example.test/cb'), McpDestinationUri::normalize('https://example.test/CB'));
    }

    public function test_the_key_is_the_same_for_the_same_normalized_url_and_differs_otherwise(): void
    {
        $key = McpDestinationUri::destinationId(self::MUSE);

        $this->assertSame($key, McpDestinationUri::destinationId(McpDestinationUri::normalize('https://AGENT.meta.ai'.'/api/hatch/oauth/callback')));
        $this->assertNotSame($key, McpDestinationUri::destinationId('https://agent.meta.ai/api/hatch/oauth/callback/'));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-5[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $key);
    }

    public function test_https_and_local_http_are_accepted(): void
    {
        $this->assertNull(McpDestinationUri::problem(self::MUSE));
        $this->assertNull(McpDestinationUri::problem('http://localhost:3000/callback'));
        $this->assertNull(McpDestinationUri::problem('http://127.0.0.1/callback'));
        $this->assertNull(McpDestinationUri::problem('http://[::1]/callback'));
    }

    public function test_a_url_at_the_length_limit_is_accepted_and_one_over_is_refused(): void
    {
        $base = 'https://example.test/';
        $atLimit = $base.str_repeat('a', 2048 - strlen($base));
        $over = $base.str_repeat('a', 2048 - strlen($base) + 1);

        $this->assertNull(McpDestinationUri::problem($atLimit));
        $this->assertNotNull(McpDestinationUri::problem($over));
    }

    /** @return array<string, array{string}> */
    public static function refusedUrls(): array
    {
        return [
            'empty' => [''],
            'blank' => ['   '],
            'plain http' => ['http://agent.example.test/callback'],
            'query' => ['https://agent.example.test/callback?a=1'],
            'empty query mark' => ['https://agent.example.test/callback?'],
            'fragment' => ['https://agent.example.test/callback#x'],
            'wildcard' => ['https://*.example.test/callback'],
            'userinfo' => ['https://user@agent.example.test/callback'],
            'inner whitespace' => ['https://agent.example.test/call back'],
            'custom scheme' => ['myapp://callback'],
            'dot segment' => ['https://agent.example.test/a/../callback'],
            'no host' => ['https:///callback'],
        ];
    }

    #[DataProvider('refusedUrls')]
    public function test_urls_outside_the_rules_are_refused(string $uri): void
    {
        $this->assertNotNull(McpDestinationUri::problem($uri));
        $this->assertNull(McpDestinationUri::normalize($uri));
    }
}
