<?php

namespace Tests\Feature\Oauth;

use App\Models\McpAuditLog;
use App\Models\McpClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * T15: DCRは既定で無効(registration_endpointを広告せず /oauth/register は404)。有効にした場合は
 * redirect URIの許可リスト・レート制限・「未検証」扱い・拒否の記録が働く。routes は起動時に決まるため
 * 環境変数をアプリ起動前に設定する。
 */
class DynamicClientRegistrationTest extends TestCase
{
    use RefreshDatabase;

    private const ENV = ['MCP_DCR_ENABLED', 'MCP_REDIRECT_DOMAINS'];

    private array $original = [];

    private function enableDcr(): void
    {
        $this->setEnv('MCP_DCR_ENABLED', 'true');
        $this->setEnv('MCP_REDIRECT_DOMAINS', 'https://claude.ai,https://muse.example');
    }

    private function setEnv(string $key, string $value): void
    {
        putenv("$key=$value");
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
    }

    protected function setUp(): void
    {
        foreach (self::ENV as $key) {
            $this->original[$key] = $_ENV[$key] ?? null;
        }
        if (str_contains($this->name(), 'enabled') || str_contains($this->name(), 'dcr_on')) {
            $this->enableDcr();
        }
        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        foreach ($this->original as $key => $value) {
            $this->setEnv($key, $value ?? ($key === 'MCP_DCR_ENABLED' ? 'false' : ''));
        }
    }

    private function register(string $redirect, string $name = 'Muse'): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/oauth/register', [
            'client_name' => $name,
            'redirect_uris' => [$redirect],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'token_endpoint_auth_method' => 'none',
        ]);
    }

    public function test_dcr_is_off_by_default(): void
    {
        $this->assertFalse(config('mcp.dcr_enabled'));
        $this->assertSame([], config('mcp.redirect_domains'));
        $this->assertNotContains('*', config('mcp.redirect_domains'));

        $this->register('https://claude.ai/cb')->assertNotFound();
        $as = $this->getJson('/.well-known/oauth-authorization-server')->assertOk();
        $this->assertArrayNotHasKey('registration_endpoint', $as->json());
    }

    public function test_dcr_enabled_advertises_endpoint_and_registers_unverified_clients(): void
    {
        $this->assertTrue(config('mcp.dcr_enabled'));
        $this->assertNotContains('*', config('mcp.redirect_domains'));
        $this->assertArrayHasKey('registration_endpoint', $this->getJson('/.well-known/oauth-authorization-server')->json());

        $response = $this->register('https://claude.ai/api/mcp/auth_callback');
        $response->assertStatus(201);

        $client = McpClient::query()->findOrFail($response->json('client_id'));
        $this->assertTrue($client->dynamically_registered);
        $this->assertFalse($client->verified());
    }

    public function test_dcr_enabled_rejects_redirect_hosts_outside_the_allow_list_and_records_them(): void
    {
        $this->register('https://evil.example/cb', 'Evil Client')->assertStatus(400);

        $row = McpAuditLog::query()->where('tool_name', 'dcr_register')->firstOrFail();
        $this->assertSame('Evil Client', $row->client_name);
        $this->assertSame('evil.example', $row->redirect_host);
        $this->assertSame(0, McpClient::query()->count());
    }

    public function test_dcr_enabled_registration_is_throttled(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->register('https://claude.ai/cb')->assertStatus(201);
        }
        $this->register('https://claude.ai/cb')->assertStatus(429);
    }
}
