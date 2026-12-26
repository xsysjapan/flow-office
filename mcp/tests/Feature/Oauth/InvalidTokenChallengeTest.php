<?php

namespace Tests\Feature\Oauth;

use App\Models\McpAuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Passport\Passport;
use Tests\Concerns\DrivesOAuthFlow;
use Tests\TestCase;

/**
 * MCPの401の WWW-Authenticate(RFC 6750 §3.1・RFC 9728)。
 * - トークンを送ってきて拒否された401(無効・期限切れ・失効・backendの拒否による失効)には error="invalid_token" を付ける。
 * - トークンが無い401には error を付けない(resource_metadata だけ)。
 * - resource_metadata は従来どおり付く。401の本文は変えない。
 */
class InvalidTokenChallengeTest extends TestCase
{
    use DrivesOAuthFlow, RefreshDatabase;

    private const SCOPES = ['attendance:self:read', 'attendance:self:clock'];

    private const ACCESS_OK = ['features' => ['attendance.clock', 'attendance.entry', 'attendance.timesheet'], 'permissions' => ['attendance.read', 'attendance.update'], 'token_scopes' => ['attendance:self:clock', 'attendance:self:read', 'profile:self:read']];

    private function toolsList(?string $accessToken): \Illuminate\Testing\TestResponse
    {
        $payload = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'];

        if ($accessToken === null) {
            app()->forgetScopedInstances();
            app('auth')->guard('api')->forgetUser();

            return $this->postJson('/', $payload);
        }

        return $this->mcpCall($accessToken, $payload);
    }

    private function resourceMetadataOf(string $header): string
    {
        $this->assertSame(1, preg_match('/resource_metadata="([^"]+)"/', $header, $matches), "resource_metadata が無い: {$header}");

        return $matches[1];
    }

    public function test_a_401_without_a_token_has_no_error_parameter(): void
    {
        $response = $this->toolsList(null)->assertStatus(401);

        $header = (string) $response->headers->get('WWW-Authenticate');
        $this->assertStringStartsWith('Bearer realm="mcp", resource_metadata="', $header);
        $this->assertStringNotContainsString('error=', $header);
        $this->assertStringContainsString('/.well-known/oauth-protected-resource', $this->resourceMetadataOf($header));
    }

    public function test_a_401_for_an_invalid_token_has_error_invalid_token_and_the_resource_metadata(): void
    {
        $without = (string) $this->toolsList(null)->headers->get('WWW-Authenticate');

        $response = $this->toolsList('not-a-valid-access-token')->assertStatus(401);

        $header = (string) $response->headers->get('WWW-Authenticate');
        $this->assertStringStartsWith('Bearer realm="mcp", error="invalid_token", resource_metadata="', $header);
        $this->assertSame($this->resourceMetadataOf($without), $this->resourceMetadataOf($header));
        $response->assertExactJson(['message' => 'Unauthenticated.']);
    }

    public function test_a_401_for_an_expired_token_has_error_invalid_token(): void
    {
        $this->fakeAccess();
        $expired = new \DateInterval('PT1S');
        $expired->invert = 1;
        Passport::tokensExpireIn($expired);
        $this->app->forgetInstance(\League\OAuth2\Server\AuthorizationServer::class);
        $tokens = $this->obtainTokens($this->createClient(), self::SCOPES);

        $response = $this->toolsList($tokens['access_token'])->assertStatus(401);

        $this->assertStringStartsWith('Bearer realm="mcp", error="invalid_token", resource_metadata="', (string) $response->headers->get('WWW-Authenticate'));
    }

    public function test_a_401_for_a_token_revoked_by_a_refresh_has_error_invalid_token(): void
    {
        $client = $this->createClient();
        $tokens = $this->obtainTokens($client, self::SCOPES);
        $this->fakeAccess();
        $this->postJson('/oauth/token', [
            'grant_type' => 'refresh_token',
            'refresh_token' => $tokens['refresh_token'],
            'client_id' => (string) $client->getKey(),
        ])->assertOk();

        // リフレッシュで古いアクセストークンは失効している。
        $response = $this->toolsList($tokens['access_token'])->assertStatus(401);

        $this->assertStringStartsWith('Bearer realm="mcp", error="invalid_token", resource_metadata="', (string) $response->headers->get('WWW-Authenticate'));
    }

    public function test_a_tool_call_that_revokes_the_link_keeps_the_json_body_and_adds_error_invalid_token(): void
    {
        $client = $this->createClient();
        $tokens = $this->obtainTokens($client, self::SCOPES);
        $this->fakeBackend([
            '*/access/me' => Http::response(self::ACCESS_OK, 200),
            '*/attendance/clock-in' => Http::response(['message' => 'Unauthenticated.'], 401),
        ]);

        $response = $this->mcpCall($tokens['access_token'], [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'clock_in', 'arguments' => (object) []],
        ])->assertStatus(401);

        $header = (string) $response->headers->get('WWW-Authenticate');
        $this->assertStringStartsWith('Bearer realm="mcp", error="invalid_token", resource_metadata="', $header);
        $response->assertJsonPath('error', 'invalid_token');
        $this->assertSame(1, McpAuditLog::query()->where('result', McpAuditLog::RESULT_REVOKED)->count());
    }
}
