<?php

namespace Tests\Feature\Oauth;

use App\Models\McpAuditLog;
use App\Models\McpClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * T15: DCRは既定で無効(registration_endpointを広告せず /oauth/register は404)。有効にした場合は
 * redirect URIの許可リスト・レート制限・DCR(未信頼の候補)扱い・拒否の記録が働く。routes は起動時に決まるため
 * 環境変数をアプリ起動前に設定する(setUp で振り分け。dcrEnvFor を参照)。
 *
 * MCP_REDIRECT_DOMAINS の意味: 未設定(null)なら既定のオリジン、設定されていればその値だけ(空文字=許可なし)。
 */
class DynamicClientRegistrationTest extends TestCase
{
    use RefreshDatabase;

    private const ENV = ['MCP_DCR_ENABLED', 'MCP_REDIRECT_DOMAINS'];

    private const DEFAULT_ORIGINS = [
        'https://claude.ai',
        'https://claude.com',
        'https://chatgpt.com',
        'https://agent.meta.ai',
    ];

    private array $original = [];

    private function currentEnv(string $key): ?string
    {
        $value = getenv($key);

        return $value === false ? null : $value;
    }

    /** $value が null のときは未設定(unset)にする。 */
    private function setEnv(string $key, ?string $value): void
    {
        if ($value === null) {
            putenv($key);
            unset($_ENV[$key], $_SERVER[$key]);

            return;
        }
        putenv("$key=$value");
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
    }

    /**
     * テスト名で起動時の環境変数を決める(routes は起動時に確定するため、parent::setUp() より前に設定する)。
     * null は未設定を表す。
     *
     * @return array<string, string|null>
     */
    private function dcrEnvFor(string $test): array
    {
        if (str_contains($test, 'default_origins')) {
            return ['MCP_DCR_ENABLED' => 'true', 'MCP_REDIRECT_DOMAINS' => null];
        }
        if (str_contains($test, 'env_override')) {
            return ['MCP_DCR_ENABLED' => 'true', 'MCP_REDIRECT_DOMAINS' => 'https://muse.example'];
        }
        if (str_contains($test, 'empty_env')) {
            return ['MCP_DCR_ENABLED' => 'true', 'MCP_REDIRECT_DOMAINS' => ''];
        }
        if (str_contains($test, 'dcr_enabled')) {
            return ['MCP_DCR_ENABLED' => 'true', 'MCP_REDIRECT_DOMAINS' => 'https://claude.ai,https://muse.example'];
        }

        return [];
    }

    protected function setUp(): void
    {
        foreach (self::ENV as $key) {
            $this->original[$key] = $this->currentEnv($key);
        }
        foreach ($this->dcrEnvFor($this->name()) as $key => $value) {
            $this->setEnv($key, $value);
        }
        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        foreach ($this->original as $key => $value) {
            $this->setEnv($key, $value);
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
        $this->assertSame(self::DEFAULT_ORIGINS, config('mcp.redirect_domains'));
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

    public function test_dcr_enabled_default_origins_accept_the_redirect_uris_of_the_major_ai_services(): void
    {
        // MCP_REDIRECT_DOMAINS 未設定 → 既定の4オリジン。Claude・ChatGPTのコールバックは docs/25 の想定値(実機未確認)。
        $this->assertSame(self::DEFAULT_ORIGINS, config('mcp.redirect_domains'));

        $this->register('https://claude.ai/api/mcp/auth_callback', 'Claude')->assertStatus(201);
        $this->register('https://claude.com/api/mcp/auth_callback', 'Claude 2')->assertStatus(201);
        $this->register('https://chatgpt.com/connector_platform_oauth_redirect', 'ChatGPT')->assertStatus(201);
        $this->register('https://agent.meta.ai/api/hatch/oauth/callback', 'Muse')->assertStatus(201);

        $this->assertSame(4, McpClient::query()->count());
    }

    public function test_dcr_enabled_default_origins_reject_other_hosts_including_prefix_lookalikes(): void
    {
        $this->register('https://evil.example/cb', 'Evil')->assertStatus(400);
        $this->register('https://claude.ai.evil.example/cb', 'Lookalike')->assertStatus(400);
        $this->register('http://agent.meta.ai/api/hatch/oauth/callback', 'Plain http')->assertStatus(400);

        $this->assertSame(0, McpClient::query()->count());
    }

    public function test_dcr_enabled_env_override_replaces_the_defaults(): void
    {
        // MCP_REDIRECT_DOMAINS=https://muse.example のみ → 既定(claude.ai等)は使われない
        $this->assertSame(['https://muse.example'], config('mcp.redirect_domains'));

        $this->register('https://claude.ai/api/mcp/auth_callback', 'Claude')->assertStatus(400);
        $this->register('https://chatgpt.com/connector_platform_oauth_redirect', 'ChatGPT')->assertStatus(400);
        $this->register('https://muse.example/cb', 'Muse')->assertStatus(201);
    }

    public function test_dcr_enabled_empty_env_allows_no_origin(): void
    {
        // MCP_REDIRECT_DOMAINS= (空文字) は「許可なし」。未設定(既定)とは区別する。
        $this->assertSame([], config('mcp.redirect_domains'));

        $this->register('https://claude.ai/api/mcp/auth_callback', 'Claude')->assertStatus(400);
        $this->register('https://agent.meta.ai/api/hatch/oauth/callback', 'Muse')->assertStatus(400);

        $this->assertSame(0, McpClient::query()->count());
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

    public function test_dcr_enabled_public_registration_is_stored_and_answered_as_none(): void
    {
        $response = $this->postJson('/oauth/register', $this->registrationBody())->assertStatus(201);

        $this->assertSame('none', $response->json('token_endpoint_auth_method'));
        $this->assertSame(['authorization_code', 'refresh_token'], $response->json('grant_types'));
        $client = McpClient::query()->findOrFail($response->json('client_id'));
        $this->assertSame('none', $client->token_endpoint_auth_method);
        $this->assertNull($client->secret);
    }

    public function test_dcr_enabled_replaces_a_requested_confidential_or_other_auth_method_with_none(): void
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

    public function test_dcr_enabled_accepts_unsupported_grant_types_and_answers_the_supported_ones(): void
    {
        $response = $this->postJson('/oauth/register', $this->registrationBody([
            'grant_types' => ['client_credentials', 'urn:ietf:params:oauth:grant-type:device_code', 'authorization_code', 'refresh_token'],
        ]))->assertStatus(201);

        $this->assertSame(['authorization_code', 'refresh_token'], $response->json('grant_types'));
        $this->assertSame(['authorization_code', 'refresh_token'], McpClient::query()->findOrFail($response->json('client_id'))->grant_types);
    }

    public function test_dcr_enabled_success_is_recorded_with_the_requested_and_granted_values(): void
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

    public function test_dcr_enabled_rejection_is_recorded_with_the_requested_values(): void
    {
        $this->postJson('/oauth/register', $this->registrationBody([
            'client_name' => 'Evil Client',
            'redirect_uris' => ['https://evil.example/cb'],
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

    public function test_dcr_enabled_audit_detail_keeps_only_safe_characters_and_never_the_secret_or_the_body(): void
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
