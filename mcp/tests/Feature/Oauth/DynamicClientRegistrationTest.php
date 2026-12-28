<?php

namespace Tests\Feature\Oauth;

use App\Models\McpAuditLog;
use App\Models\McpClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * T15: DCRは常に有効(registration_endpointを常に広告し、/oauth/register は常に受け付ける)。
 * redirect URIの許可オリジンは設けず、形式の検証(ClientRegistrar の規則)・レート制限・DCR扱い・拒否の記録が働く。
 */
class DynamicClientRegistrationTest extends TestCase
{
    use RefreshDatabase;

    private function register(string $redirect, string $name = 'Muse'): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/oauth/register', [
            'client_name' => $name,
            'redirect_uris' => [$redirect],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'token_endpoint_auth_method' => 'none',
        ]);
    }

    public function test_dcr_is_always_enabled_and_advertised(): void
    {
        $as = $this->getJson('/.well-known/oauth-authorization-server')->assertOk();
        $this->assertSame(route('mcp.oauth.register'), $as->json('registration_endpoint'));
        $this->assertSame(['*'], config('mcp.redirect_domains'));
    }

    public function test_dcr_registers_unverified_clients(): void
    {
        $response = $this->register('https://claude.ai/api/mcp/auth_callback');
        $response->assertStatus(201);

        $client = McpClient::query()->findOrFail($response->json('client_id'));
        $this->assertTrue($client->dynamically_registered);
        $this->assertFalse($client->verified());
    }

    public function test_dcr_accepts_any_https_redirect_uri_without_an_allow_list(): void
    {
        $this->register('https://random.example/cb', 'Random')->assertStatus(201);
        $this->register('https://muse.example:8443/cb?x=1', 'Muse')->assertStatus(201);
        $this->register('https://claude.ai.evil.example/cb', 'Lookalike')->assertStatus(201);

        $this->assertSame(3, McpClient::query()->count());
    }

    public function test_dcr_accepts_http_only_for_localhost(): void
    {
        $this->register('http://localhost:3000/cb', 'Local')->assertStatus(201);
        $this->register('http://127.0.0.1/cb', 'Loopback')->assertStatus(201);
        $this->register('http://[::1]:8080/cb', 'Loopback v6')->assertStatus(201);

        $this->register('http://evil.example/cb', 'Plain http')->assertStatus(400)->assertJson(['error' => 'invalid_redirect_uri']);
        $this->register('http://localhost.evil.example/cb', 'Lookalike')->assertStatus(400);
        $this->assertSame(3, McpClient::query()->count());
    }

    public function test_dcr_rejects_invalid_redirect_uris_and_records_them(): void
    {
        $this->register('http://evil.example/cb', 'Evil Client')->assertStatus(400);

        $row = McpAuditLog::query()->where('tool_name', 'dcr_register')->firstOrFail();
        $this->assertSame(McpAuditLog::RESULT_FORBIDDEN, $row->result);
        $this->assertSame('Evil Client', $row->client_name);
        $this->assertSame('evil.example', $row->redirect_host);
        $this->assertSame(0, McpClient::query()->count());
    }

    public function test_dcr_rejects_fragment_custom_scheme_and_userinfo(): void
    {
        foreach (['https://a.example/cb#frag', 'myapp://callback', 'https://user:pw@a.example/cb', 'https://a.example/../cb', 'https://a.example/*'] as $uri) {
            $this->register($uri)->assertStatus(400)->assertJson(['error' => 'invalid_redirect_uri']);
        }
        $this->assertSame(0, McpClient::query()->count());
    }

    public function test_dcr_rejects_more_than_ten_redirect_uris_and_accepts_ten(): void
    {
        $uris = fn (int $n) => array_map(fn ($i) => "https://a.example/cb{$i}", range(1, $n));

        $this->postJson('/oauth/register', $this->registrationBody(['redirect_uris' => $uris(11)]))->assertStatus(400);
        $this->postJson('/oauth/register', $this->registrationBody(['redirect_uris' => $uris(10)]))->assertStatus(201);
    }

    public function test_dcr_rejects_duplicate_redirect_uris_after_normalization(): void
    {
        $this->postJson('/oauth/register', $this->registrationBody([
            'redirect_uris' => ['https://A.example/cb', 'https://a.example:443/cb'],
        ]))->assertStatus(400)->assertJson(['error' => 'invalid_redirect_uri']);
        $this->assertSame(0, McpClient::query()->count());
    }

    public function test_dcr_registration_is_throttled(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->register('https://claude.ai/cb')->assertStatus(201);
        }
        $this->register('https://claude.ai/cb')->assertStatus(429);
    }

    /** @return array<string, mixed> */
    private function registrationBody(array $overrides = []): array
    {
        return [
            'client_name' => 'Muse',
            'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'token_endpoint_auth_method' => 'none',
            ...$overrides,
        ];
    }

    private function dcrAudit(): McpAuditLog
    {
        return McpAuditLog::query()->where('tool_name', 'dcr_register')->latest('id')->firstOrFail();
    }

    public function test_dcr_public_registration_is_stored_and_answered_as_none(): void
    {
        $response = $this->postJson('/oauth/register', $this->registrationBody())->assertStatus(201);

        $this->assertSame('none', $response->json('token_endpoint_auth_method'));
        $this->assertSame(['authorization_code', 'refresh_token'], $response->json('grant_types'));
        $client = McpClient::query()->findOrFail($response->json('client_id'));
        $this->assertSame('none', $client->token_endpoint_auth_method);
        $this->assertNull($client->secret);
    }

    public function test_dcr_replaces_a_requested_confidential_or_other_auth_method_with_none(): void
    {
        foreach (['client_secret_basic', 'client_secret_post', 'private_key_jwt'] as $index => $requested) {
            $response = $this->postJson('/oauth/register', $this->registrationBody([
                'client_name' => "Requested {$requested}",
                'redirect_uris' => ["https://claude.ai/api/mcp/auth_{$index}"],
                'token_endpoint_auth_method' => $requested,
            ]))->assertStatus(201);

            $this->assertSame('none', $response->json('token_endpoint_auth_method'), $requested);
            $client = McpClient::query()->findOrFail($response->json('client_id'));
            $this->assertSame('none', $client->token_endpoint_auth_method, $requested);
            $this->assertNull($client->secret, $requested);
        }
    }

    public function test_dcr_accepts_unsupported_grant_types_and_answers_the_supported_ones(): void
    {
        $response = $this->postJson('/oauth/register', $this->registrationBody([
            'grant_types' => ['client_credentials', 'urn:ietf:params:oauth:grant-type:device_code', 'authorization_code', 'refresh_token'],
        ]))->assertStatus(201);

        $this->assertSame(['authorization_code', 'refresh_token'], $response->json('grant_types'));
        $this->assertSame(['authorization_code', 'refresh_token'], McpClient::query()->findOrFail($response->json('client_id'))->grant_types);
    }

    public function test_dcr_success_is_recorded_with_the_requested_and_granted_values(): void
    {
        $response = $this->postJson('/oauth/register', $this->registrationBody([
            'token_endpoint_auth_method' => 'client_secret_basic',
            'grant_types' => ['client_credentials', 'authorization_code', 'refresh_token'],
        ]))->assertStatus(201);

        $row = $this->dcrAudit();
        $this->assertSame(McpAuditLog::RESULT_SUCCESS, $row->result);
        $this->assertSame($response->json('client_id'), $row->client_id);
        $this->assertSame('Muse', $row->client_name);
        $this->assertSame('claude.ai', $row->redirect_host);
        $this->assertSame(
            'requested_auth=client_secret_basic; granted_auth=none; requested_grants=client_credentials,authorization_code,refresh_token; granted_grants=authorization_code,refresh_token',
            $row->detail,
        );
    }

    public function test_dcr_rejection_is_recorded_with_the_requested_values(): void
    {
        $this->postJson('/oauth/register', $this->registrationBody([
            'client_name' => 'Evil Client',
            'redirect_uris' => ['http://evil.example/cb'],
            'token_endpoint_auth_method' => 'client_secret_post',
        ]))->assertStatus(400);

        $row = $this->dcrAudit();
        $this->assertSame(McpAuditLog::RESULT_FORBIDDEN, $row->result);
        $this->assertSame('Evil Client', $row->client_name);
        $this->assertSame('evil.example', $row->redirect_host);
        $this->assertSame(
            'requested_auth=client_secret_post; granted_auth=none; requested_grants=authorization_code,refresh_token; granted_grants=authorization_code,refresh_token',
            $row->detail,
        );
    }

    public function test_dcr_audit_detail_keeps_only_safe_characters_and_never_the_secret_or_the_body(): void
    {
        $this->postJson('/oauth/register', $this->registrationBody([
            'token_endpoint_auth_method' => 'basic; granted_auth=evil',
            'client_secret' => 'leak-attempt-secret-value',
            'grant_types' => [str_repeat('g', 300)],
        ]))->assertStatus(201);

        $row = $this->dcrAudit();
        $this->assertSame(
            'requested_auth=basicgranted_authevil; granted_auth=none; requested_grants='.str_repeat('g', 80).'; granted_grants=authorization_code,refresh_token',
            $row->detail,
        );
        $this->assertStringNotContainsString('leak-attempt-secret-value', (string) json_encode(McpAuditLog::query()->get()->toArray()));
        $this->assertLessThanOrEqual(255, mb_strlen((string) $row->detail));
    }
}
