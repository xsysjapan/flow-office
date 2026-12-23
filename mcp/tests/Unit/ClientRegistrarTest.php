<?php

namespace Tests\Unit;

use App\OAuth\ClientRegistrar;
use App\OAuth\ClientValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * redirect URIの検証表(docs/changesets/20261224-admin-oauth-client-management R6)と名前の検証。
 */
class ClientRegistrarTest extends TestCase
{
    /** @return array<string, array{0: string}> */
    public static function validRedirectUris(): array
    {
        return [
            'https' => ['https://claude.ai/api/mcp/auth_callback'],
            'https with port' => ['https://claude.example:8443/cb'],
            'http localhost' => ['http://localhost/cb'],
            'http localhost with port' => ['http://localhost:3000/cb'],
            'http 127.0.0.1' => ['http://127.0.0.1:8080/cb'],
            'http ipv6 loopback' => ['http://[::1]:8080/cb'],
            'https ipv6 literal' => ['https://[2001:db8::1]/cb'],
            'query allowed' => ['https://claude.example/cb?x=1'],
        ];
    }

    /** @return array<string, array{0: string}> */
    public static function invalidRedirectUris(): array
    {
        return [
            'http non-local' => ['http://agent.example/cb'],
            'http localhost suffix host' => ['http://localhost.evil.com/cb'],
            'http localhost-like sub domain' => ['http://127.0.0.1.evil.com/cb'],
            'userinfo' => ['https://a@evil/cb'],
            'userinfo with password' => ['https://user:pass@evil.example/cb'],
            'fragment' => ['https://claude.example/cb#frag'],
            'empty fragment' => ['https://claude.example/cb#'],
            'wildcard host' => ['https://*.x/cb'],
            'wildcard path' => ['https://claude.example/*'],
            'backslash' => ['https://claude.example\\cb'],
            'dot-dot in path' => ['https://x/../y'],
            'encoded dot-dot in path' => ['https://x/%2e%2e/y'],
            'custom scheme' => ['myapp://callback'],
            'javascript scheme' => ['javascript:alert(1)'],
            'ftp scheme' => ['ftp://claude.example/cb'],
            'no host' => ['https:///cb'],
            'relative' => ['/cb'],
            'whitespace' => ['https://claude.example/a b'],
            'control char' => ["https://claude.example/\x01cb"],
            'too long' => ['https://claude.example/'.str_repeat('a', 2048)],
            'invalid host char' => ['https://exa_mple..com/cb'],
        ];
    }

    #[DataProvider('validRedirectUris')]
    public function test_valid_redirect_uri_is_accepted(string $uri): void
    {
        $result = app(ClientRegistrar::class)->validate('Client', [$uri]);

        $this->assertSame([$uri], $result['redirect_uris']);
    }

    #[DataProvider('invalidRedirectUris')]
    public function test_invalid_redirect_uri_is_rejected(string $uri): void
    {
        $this->expectException(ClientValidationException::class);

        app(ClientRegistrar::class)->validate('Client', [$uri]);
    }

    public function test_the_error_is_keyed_by_the_index_of_the_invalid_uri(): void
    {
        try {
            app(ClientRegistrar::class)->validate('Client', ['https://ok.example/cb', 'http://evil.example/cb']);
            $this->fail('expected a validation exception');
        } catch (ClientValidationException $e) {
            $this->assertSame(['redirect_uris.1'], array_keys($e->errors));
        }
    }

    public function test_one_to_ten_uris_are_allowed_and_more_or_none_are_rejected(): void
    {
        $registrar = app(ClientRegistrar::class);

        $ten = array_map(fn (int $i): string => "https://c{$i}.example/cb", range(1, 10));
        $this->assertCount(10, $registrar->validate('Client', $ten)['redirect_uris']);

        $eleven = array_map(fn (int $i): string => "https://c{$i}.example/cb", range(1, 11));
        $this->assertRejected(fn () => $registrar->validate('Client', $eleven));
        $this->assertRejected(fn () => $registrar->validate('Client', []));
    }

    /** @return array<string, array{0: array<int, string>}> */
    public static function duplicateUris(): array
    {
        return [
            'exact duplicate' => [['https://a.example/cb', 'https://a.example/cb']],
            'host case' => [['https://a.example/cb', 'HTTPS://A.EXAMPLE/cb']],
            'default port' => [['https://a.example/cb', 'https://a.example:443/cb']],
            'empty path is root' => [['https://a.example', 'https://a.example/']],
        ];
    }

    #[DataProvider('duplicateUris')]
    public function test_duplicates_after_normalization_are_rejected(array $uris): void
    {
        $this->assertRejected(fn () => app(ClientRegistrar::class)->validate('Client', $uris));
    }

    public function test_non_string_uri_is_rejected(): void
    {
        $this->assertRejected(fn () => app(ClientRegistrar::class)->validate('Client', [123]));
    }

    /** @return array<string, array{0: string}> */
    public static function invalidNames(): array
    {
        return [
            'empty' => [''],
            'spaces only' => ['   '],
            'too long' => [str_repeat('名', 256)],
        ];
    }

    #[DataProvider('invalidNames')]
    public function test_name_must_be_1_to_255_characters(string $name): void
    {
        $this->assertRejected(fn () => app(ClientRegistrar::class)->validate($name, ['https://a.example/cb']));
    }

    public function test_name_is_trimmed_and_255_characters_are_allowed(): void
    {
        $registrar = app(ClientRegistrar::class);

        $this->assertSame('Claude', $registrar->validate('  Claude  ', ['https://a.example/cb'])['name']);
        $this->assertSame(str_repeat('名', 255), $registrar->validate(str_repeat('名', 255), ['https://a.example/cb'])['name']);
    }

    protected function assertRejected(callable $callable): void
    {
        try {
            $callable();
            $this->fail('expected ClientValidationException');
        } catch (ClientValidationException) {
            $this->addToAssertionCount(1);
        }
    }
}
