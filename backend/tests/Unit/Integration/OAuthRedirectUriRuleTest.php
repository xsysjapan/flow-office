<?php

namespace Tests\Unit\Integration;

use App\Domain\Integration\Support\OAuthRedirectUriRule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * OAuth2クライアントのredirect URIの検証規則(docs/changesets/20261224-admin-oauth-client-management 決定4・R6)。
 * 業務ルールは直接呼べる単位(OAuthRedirectUriRule)で確かめる(domain-test)。
 */
class OAuthRedirectUriRuleTest extends TestCase
{
    /** @return iterable<string, array{0: string}> */
    public static function validUris(): iterable
    {
        yield 'https' => ['https://claude.ai/api/mcp/auth_callback'];
        yield 'https with port and query' => ['https://app.example.com:8443/cb?x=1'];
        yield 'http localhost' => ['http://localhost:3000/callback'];
        yield 'http 127.0.0.1' => ['http://127.0.0.1/callback'];
        yield 'http IPv6 loopback' => ['http://[::1]:8080/callback'];
        yield 'http localhost upper case host' => ['http://LOCALHOST/callback'];
    }

    /** @return iterable<string, array{0: mixed}> */
    public static function invalidUris(): iterable
    {
        yield 'http non-local host' => ['http://example.com/callback'];
        yield 'http lookalike host' => ['http://localhost.example.com/callback'];
        yield 'wildcard' => ['https://*.example.com/callback'];
        yield 'userinfo' => ['https://user@example.com/callback'];
        yield 'userinfo with password' => ['https://user:pass@example.com/callback'];
        yield 'fragment' => ['https://example.com/callback#frag'];
        yield 'dot dot path' => ['https://example.com/a/../callback'];
        yield 'backslash' => ['https://example.com\\callback'];
        yield 'custom scheme' => ['myapp://callback'];
        yield 'javascript scheme' => ['javascript:alert(1)'];
        yield 'no scheme' => ['example.com/callback'];
        yield 'empty' => [''];
        yield 'not a string' => [123];
        yield 'too long' => ['https://example.com/'.str_repeat('a', 2048)];
    }

    #[DataProvider('validUris')]
    public function test_allowed_redirect_uris_pass(string $uri): void
    {
        $this->assertNull(OAuthRedirectUriRule::problem($uri));
    }

    #[DataProvider('invalidUris')]
    public function test_disallowed_redirect_uris_have_a_problem(mixed $uri): void
    {
        $this->assertNotNull(OAuthRedirectUriRule::problem($uri));
    }

    public function test_the_length_limit_is_inclusive_at_2048_characters(): void
    {
        $uri = 'https://example.com/'.str_repeat('a', 2048 - strlen('https://example.com/'));

        $this->assertSame(2048, strlen($uri));
        $this->assertNull(OAuthRedirectUriRule::problem($uri));
    }

    public function test_normalization_treats_scheme_and_host_case_as_the_same_uri(): void
    {
        $this->assertSame(
            OAuthRedirectUriRule::normalize('https://Example.COM/cb'),
            OAuthRedirectUriRule::normalize('https://example.com/cb'),
        );
        $this->assertNotSame(
            OAuthRedirectUriRule::normalize('https://example.com/cb'),
            OAuthRedirectUriRule::normalize('https://example.com/other'),
        );
    }
}
