<?php

namespace Tests\Feature\Oauth;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * T01: 未認証のMCPアクセスは401+WWW-Authenticateで、PRM→認可サーバーmetadataをたどれる(サブパス運用でも)。
 * T07: MCP_ENABLED=false で MCP・OAuth の全ルートが503。
 */
class DiscoveryTest extends TestCase
{
    use RefreshDatabase;

    private function followDiscovery(string $publicUrl): void
    {
        $this->usePublicUrl($publicUrl);
        $internal = 'http://localhost';

        // 1. 未認証のMCP呼び出しは401。WWW-Authenticateのresource_metadataがPRMを指す。
        $response = $this->postJson($internal, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
        $response->assertStatus(401);
        $header = (string) $response->headers->get('WWW-Authenticate');
        $this->assertMatchesRegularExpression('/^Bearer realm="mcp", resource_metadata="([^"]+)"$/', $header);
        preg_match('/resource_metadata="([^"]+)"/', $header, $m);
        $metadataUrl = $m[1];
        $this->assertSame($publicUrl.'/.well-known/oauth-protected-resource', $metadataUrl);

        // 2. PRM: resource は公開URL(MCPのURL)そのもの。サブパスが二重にならない。
        $prm = $this->getJson($internal.'/.well-known/oauth-protected-resource');
        $prm->assertOk()->assertJson(['resource' => $publicUrl, 'authorization_servers' => [$publicUrl], 'scopes_supported' => ['mcp:use']]);

        // 3. 認可サーバーmetadata: issuer・各エンドポイントが公開URL配下。S256のみ・DCRは広告しない。
        $as = $this->getJson($internal.'/.well-known/oauth-authorization-server');
        $as->assertOk()->assertJson([
            'issuer' => $publicUrl,
            'authorization_endpoint' => $publicUrl.'/oauth/authorize',
            'token_endpoint' => $publicUrl.'/oauth/token',
            'code_challenge_methods_supported' => ['S256'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'scopes_supported' => ['mcp:use'],
        ]);
        $this->assertSame(route('mcp.oauth.register'), $as->json('registration_endpoint'));
    }

    public function test_unauthenticated_request_leads_to_metadata(): void
    {
        $this->followDiscovery('http://localhost');
    }

    public function test_discovery_works_under_a_sub_path_public_url(): void
    {
        $this->followDiscovery('https://example.com/flow-office/mcp');
    }

    public function test_path_style_metadata_at_the_host_root_matches_the_sub_path_public_url(): void
    {
        $this->usePublicUrl('https://example.com/flow-office/mcp');

        // RFC 9728: クライアントは /.well-known/oauth-protected-resource/<リソースのパス> を問い合わせる(ホスト直下)。
        // プロキシがこのパスをそのままmcp/へ転送する(サブパスのbase URLは付かない)。
        $this->getJson('https://example.com/.well-known/oauth-protected-resource/flow-office/mcp')
            ->assertOk()
            ->assertJson(['resource' => 'https://example.com/flow-office/mcp']);
        $this->getJson('https://example.com/.well-known/oauth-authorization-server/flow-office/mcp')
            ->assertOk()
            ->assertJson(['issuer' => 'https://example.com/flow-office/mcp']);
    }

    public function test_get_and_delete_on_the_mcp_endpoint_are_405(): void
    {
        $this->get('/')->assertStatus(405)->assertHeader('Allow', 'POST');
        $this->delete('/')->assertStatus(405);
    }

    public function test_everything_is_503_when_mcp_is_disabled(): void
    {
        config(['mcp.enabled' => false]);
        $client = $this->createClient();

        $this->postJson('/', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertStatus(503);
        $this->get('/')->assertStatus(503);
        $this->postJson('/oauth/token', ['grant_type' => 'authorization_code'])->assertStatus(503);
        $this->get('/oauth/authorize?client_id='.$client->getKey())->assertStatus(503);
        $this->get('/oauth/login')->assertStatus(503);
        $this->get('/oauth/link/callback?code=x')->assertStatus(503);
        $this->getJson('/.well-known/oauth-protected-resource')->assertStatus(503);
        $this->getJson('/.well-known/oauth-protected-resource/flow-office/mcp')->assertStatus(503);
        $this->getJson('/.well-known/oauth-authorization-server')->assertStatus(503);
    }

    public function test_existing_bearer_tokens_stop_working_when_mcp_is_disabled(): void
    {
        $this->actingAsLinkedUser(['attendance:self:read']);
        config(['mcp.enabled' => false]);

        $this->postJson('/', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertStatus(503);
    }
}
