<?php

namespace Tests\Unit\Integration;

use App\Domain\EventSourcing\Exceptions\DomainRuleException;
use App\Domain\Integration\Services\McpLinkRequestVerifier;
use Firebase\JWT\JWT;
use Tests\Concerns\BuildsMcpLinkRequests;
use Tests\TestCase;

/**
 * 署名付きrequest(JWT)の検証ルール(alg固定・署名・exp・iss・claimsの形・callback許可リスト)。
 */
class McpLinkRequestVerifierTest extends TestCase
{
    use BuildsMcpLinkRequests;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureMcpLink();
    }

    public function test_valid_request_is_decoded(): void
    {
        $claims = (new McpLinkRequestVerifier)->verify($this->mcpLinkRequest());

        $this->assertSame('Claude', $claims['client_name']);
        $this->assertTrue($claims['verified']);
        $this->assertContains('profile:self:read', $claims['scopes']);
    }

    public function test_rejects_invalid_requests(): void
    {
        $verifier = new McpLinkRequestVerifier;
        $cases = [
            'alg none' => $this->unsigned(),
            'expired' => $this->mcpLinkRequest(['exp' => time() - 10]),
            'bad signature' => $this->mcpLinkRequest([], 'another-key-0123456789abcdef0123456789'),
            'other alg HS512' => $this->mcpLinkRequest([], str_repeat('k', 64), 'HS512'),
            'bad iss' => $this->mcpLinkRequest(['iss' => 'someone']),
            'short nonce' => $this->mcpLinkRequest(['nonce' => 'short']),
            'missing callback' => $this->mcpLinkRequest(['callback' => null]),
            'verified not bool' => $this->mcpLinkRequest(['verified' => 'yes']),
            'garbage' => 'not-a-jwt',
        ];

        foreach ($cases as $name => $jwt) {
            try {
                $verifier->verify($jwt);
                $this->fail("{$name} should be rejected");
            } catch (DomainRuleException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_rejects_when_request_key_is_not_configured(): void
    {
        config(['mcp_link.request_key' => null]);

        $this->expectException(DomainRuleException::class);
        (new McpLinkRequestVerifier)->verify($this->mcpLinkRequest());
    }

    public function test_callback_is_matched_exactly_and_query_is_appended(): void
    {
        $verifier = new McpLinkRequestVerifier;

        $this->assertTrue($verifier->isCallbackAllowed(self::MCP_CALLBACK));
        $this->assertFalse($verifier->isCallbackAllowed(self::MCP_CALLBACK.'/'));
        $this->assertFalse($verifier->isCallbackAllowed(self::MCP_CALLBACK.'?x=1'));
        $this->assertFalse($verifier->isCallbackAllowed('https://evil.example.test/oauth/link/callback'));
        $this->assertSame('https://a.test/cb?code=1', McpLinkRequestVerifier::appendQuery('https://a.test/cb', 'code=1'));
        $this->assertSame('https://a.test/cb?x=1&code=1', McpLinkRequestVerifier::appendQuery('https://a.test/cb?x=1', 'code=1'));
    }

    private function unsigned(): string
    {
        $encode = fn (array $data) => JWT::urlsafeB64Encode((string) json_encode($data));

        return $encode(['typ' => 'JWT', 'alg' => 'none']).'.'.$encode([
            'iss' => 'flow-office-mcp', 'client_id' => 'c', 'client_name' => 'n', 'verified' => true, 'redirect_host' => 'h',
            'scopes' => ['profile:self:read'], 'nonce' => str_repeat('a', 32), 'callback' => self::MCP_CALLBACK, 'exp' => time() + 600,
        ]).'.';
    }
}
