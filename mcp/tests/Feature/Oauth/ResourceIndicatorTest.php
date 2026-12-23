<?php

namespace Tests\Feature\Oauth;

use App\Mcp\Support\LinkSession;
use App\Models\McpAuditLog;
use App\Models\McpClient;
use App\OAuth\ResourceIndicator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\DrivesOAuthFlow;
use Tests\TestCase;

/**
 * RFC 8707 の resource 検査(認可・トークン)。mcp.resource_enforcement の off / log / enforce の挙動、
 * 正規化、拒否の位置(承認ページより前・コードの消費より前)、PRM の resource との一致を確かめる。
 */
class ResourceIndicatorTest extends TestCase
{
    use DrivesOAuthFlow, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // 公開URLを強制すると相対パスのテストリクエストがAPP_URL基準になるため、APP_URLのまま正規URIを使う。
        config(['mcp.resource_enforcement' => 'enforce']);
    }

    /** 正規リソースURI(テストのAPP_URL・mcp.path から導出した値)。 */
    private function canonical(): string
    {
        return ResourceIndicator::resourceUri();
    }

    /** 正規URIと同じ先の、大文字のscheme・host版。 */
    private function upperCanonical(): string
    {
        return preg_replace_callback('~^(\w+)://([^/]+)~', fn (array $m): string => strtoupper($m[1]).'://'.strtoupper($m[2]), $this->canonical());
    }

    /** 認可リクエストの生のクエリに resource の列を付けて送る。$rawResources は `&resource=...` の並び。 */
    private function authorizeRaw(McpClient $client, string $rawResources, array $override = []): TestResponse
    {
        $pkce = $this->pkce();

        return $this->get('/oauth/authorize?'.http_build_query($this->authorizeQuery($client, $pkce['challenge'], $override)).$rawResources);
    }

    private function resourceParam(string $value): string
    {
        return '&resource='.rawurlencode($value);
    }

    /** フォーム本文でトークンリクエストを送る。$rawExtra は本文末尾に付ける生の文字列。 */
    private function formToken(array $params, string $rawExtra = ''): TestResponse
    {
        $body = http_build_query($params).$rawExtra;

        // 生の本文(getContent)を検査させるため content も渡す。Passport が読む解析済みの本文は parameters で与える。
        return $this->call('POST', '/oauth/token', $params, [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], $body);
    }

    /** @return array{code: string, verifier: string} */
    private function issueCode(McpClient $client): array
    {
        $this->fakeExchange();
        $pkce = $this->pkce();
        $params = $this->redirectParams($this->authorizeThroughApprovalPage($this->authorizeQuery($client, $pkce['challenge'])));

        return ['code' => $params['code'], 'verifier' => $pkce['verifier']];
    }

    private function codeParams(McpClient $client, string $code, string $verifier): array
    {
        return [
            'grant_type' => 'authorization_code',
            'client_id' => (string) $client->getKey(),
            'redirect_uri' => $client->redirect_uris[0],
            'code' => $code,
            'code_verifier' => $verifier,
        ];
    }

    private function resourceLogs()
    {
        return McpAuditLog::query()->where('tool_name', 'oauth/resource')->orderBy('id')->get();
    }

    // ---- 正規リソースURIとPRM ----

    public function test_prm_resource_equals_the_shared_resource_uri_for_mcp_path_root(): void
    {
        config(['mcp.path' => '/']);
        $this->usePublicUrl('https://example.com/flow-office/mcp');

        $this->assertSame('https://example.com/flow-office/mcp', ResourceIndicator::resourceUri());
        $this->getJson('http://localhost/.well-known/oauth-protected-resource/flow-office/mcp')
            ->assertOk()
            ->assertJson(['resource' => ResourceIndicator::resourceUri()]);
    }

    public function test_prm_resource_equals_the_shared_resource_uri_for_mcp_path_mcp(): void
    {
        config(['mcp.path' => '/mcp']);
        $this->usePublicUrl('https://example.com/flow-office');

        $this->assertSame('https://example.com/flow-office/mcp', ResourceIndicator::resourceUri());
        $this->getJson('http://localhost/.well-known/oauth-protected-resource/flow-office/mcp')
            ->assertOk()
            ->assertJson(['resource' => ResourceIndicator::resourceUri()]);
    }

    // ---- 正規化(ResourceIndicator::normalize) ----

    public function test_normalize_treats_equivalent_forms_as_the_same_and_rejects_the_rest(): void
    {
        $canonical = ResourceIndicator::normalize('https://example.com/flow-office/mcp');
        $this->assertNotNull($canonical);

        foreach ([
            'https://example.com/flow-office/mcp',
            'https://example.com/flow-office/mcp/',
            'https://example.com/flow-office/mcp//',
            'HTTPS://EXAMPLE.COM/flow-office/mcp',
            'https://Example.com:443/flow-office/mcp/',
        ] as $same) {
            $this->assertSame($canonical, ResourceIndicator::normalize($same), $same);
        }

        $this->assertSame(
            ResourceIndicator::normalize('https://h.example/a%2fb'),
            ResourceIndicator::normalize('https://h.example/a%2Fb'),
            'パーセントエンコードの16進は大文字に揃える',
        );
        $this->assertNotSame(ResourceIndicator::normalize('https://h.example:8443/a'), ResourceIndicator::normalize('https://h.example/a'));
        $this->assertNotSame(ResourceIndicator::normalize('http://h.example/a'), ResourceIndicator::normalize('https://h.example/a'));

        foreach (['', 'example.com/flow-office/mcp', 'https://example.com/flow-office/mcp?x=1', 'https://example.com/flow-office/mcp#f', 'https://example.com/flow-office/mcp?', 'https://user@example.com/a', "https://example.com/a\n"] as $bad) {
            $this->assertNull(ResourceIndicator::normalize($bad), $bad);
        }
    }

    // ---- 認可(enforce) ----

    public function test_authorize_accepts_equivalent_resource_values(): void
    {
        $client = $this->createClient();
        Http::fake();

        foreach ([$this->canonical(), $this->canonical().'/', $this->upperCanonical()] as $value) {
            $this->authorizeRaw($client, $this->resourceParam($value))->assertRedirect(route('login'));
        }
    }

    public function test_authorize_rejects_mismatched_values_with_invalid_target_and_state_before_the_approval_page(): void
    {
        $client = $this->createClient();
        Http::fake();

        $c = $this->canonical();
        $bad = [
            'https://example.com/other',
            $c.'?x=1',
            $c.'#frag',
            $c.'/other',
            preg_replace('~^https?://~', 'https://', $c).'x',
            preg_replace('~^(\w+://[^/]+)~', '$1:8443', $c),
            '',
        ];
        foreach ($bad as $value) {
            $response = $this->authorizeRaw($client, $this->resourceParam($value));
            $params = $this->redirectParams($response);
            $this->assertStringStartsWith('https://claude.example/callback?', (string) $response->headers->get('Location'), $value);
            $this->assertSame('invalid_target', $params['error'], $value);
            $this->assertSame('state-xyz', $params['state'], $value);
        }

        Http::assertNothingSent();
        $this->assertNull(app(LinkSession::class)->nonce(), '承認ページ(backend)へ進む前に拒否する');
    }

    public function test_authorize_rejects_when_any_of_multiple_resources_is_wrong_and_when_sent_as_array_or_bare(): void
    {
        $client = $this->createClient();
        Http::fake();

        $cases = [
            $this->resourceParam($this->canonical()).$this->resourceParam('https://example.com/other'),
            $this->resourceParam('https://example.com/other').$this->resourceParam($this->canonical()),
            '&resource%5B%5D='.rawurlencode($this->canonical()),
            '&resource[]='.rawurlencode($this->canonical()),
            '&resource',
        ];
        foreach ($cases as $raw) {
            $params = $this->redirectParams($this->authorizeRaw($client, $raw));
            $this->assertSame('invalid_target', $params['error'] ?? null, $raw);
        }
    }

    public function test_authorize_without_a_resource_is_not_checked(): void
    {
        $client = $this->createClient();
        Http::fake();

        $this->authorizeRaw($client, '')->assertRedirect(route('login'));
        $this->assertCount(0, $this->resourceLogs());
    }

    // ---- トークン(authorization_code)enforce ----

    public function test_token_authorization_code_rejects_mismatch_without_consuming_the_code(): void
    {
        $client = $this->createClient();
        $issued = $this->issueCode($client);

        Http::fake();
        $rejected = $this->formToken($this->codeParams($client, $issued['code'], $issued['verifier']), $this->resourceParam('https://example.com/other'));
        $rejected->assertStatus(400)->assertJson(['error' => 'invalid_target']);
        $this->assertNotEmpty($rejected->json('error_description'));
        Http::assertNothingSent();

        // 拒否で認可コードは消費されていないので、正しい resource で交換できる。
        $this->formToken($this->codeParams($client, $issued['code'], $issued['verifier']), $this->resourceParam($this->canonical()))
            ->assertOk()
            ->assertJsonStructure(['access_token', 'refresh_token']);
    }

    public function test_token_authorization_code_accepts_equivalent_values_and_rejects_array_empty_and_duplicates(): void
    {
        $client = $this->createClient();

        $issued = $this->issueCode($client);
        $this->formToken($this->codeParams($client, $issued['code'], $issued['verifier']), $this->resourceParam($this->canonical().'/'))->assertOk();

        $issued = $this->issueCode($client);
        $this->formToken($this->codeParams($client, $issued['code'], $issued['verifier']), '&resource[]='.rawurlencode($this->canonical()))
            ->assertStatus(400)->assertJson(['error' => 'invalid_target']);

        $issued = $this->issueCode($client);
        $this->formToken($this->codeParams($client, $issued['code'], $issued['verifier']), '&resource=')
            ->assertStatus(400)->assertJson(['error' => 'invalid_target']);

        $issued = $this->issueCode($client);
        $this->formToken($this->codeParams($client, $issued['code'], $issued['verifier']), $this->resourceParam($this->canonical()).$this->resourceParam('https://example.com/x'))
            ->assertStatus(400)->assertJson(['error' => 'invalid_target']);
    }

    // ---- トークン(refresh_token)は enforce でも拒否しない ----

    public function test_refresh_token_is_recorded_but_never_rejected_even_in_enforce(): void
    {
        $client = $this->createClient();
        $tokens = $this->obtainTokens($client, ['attendance:self:read']);

        $response = $this->formToken([
            'grant_type' => 'refresh_token',
            'refresh_token' => $tokens['refresh_token'],
            'client_id' => (string) $client->getKey(),
        ], $this->resourceParam('https://example.com/other'));

        $response->assertOk()->assertJsonStructure(['access_token', 'refresh_token']);
        $log = $this->resourceLogs()->last();
        $this->assertSame('mismatch', $log->result);
        $this->assertSame('https://example.com/other', $log->detail);
        $this->assertSame((string) $client->getKey(), $log->client_id);
    }

    // ---- log・off・不正値 ----

    public function test_log_mode_never_rejects_and_records_the_received_value(): void
    {
        config(['mcp.resource_enforcement' => 'log']);
        $client = $this->createClient();
        Http::fake();

        $this->authorizeRaw($client, $this->resourceParam('https://example.com/other'))->assertRedirect(route('login'));
        $this->authorizeRaw($client, $this->resourceParam($this->canonical().'/'))->assertRedirect(route('login'));

        $logs = $this->resourceLogs();
        $this->assertCount(2, $logs);
        $this->assertSame(['mismatch', 'match'], $logs->pluck('result')->all());
        $this->assertSame('https://example.com/other', $logs[0]->detail);
        $this->assertSame((string) $client->getKey(), $logs[0]->client_id);
        $this->assertNotEmpty($logs[0]->request_id);
        $this->assertNull($logs[0]->mcp_user_id);
    }

    public function test_log_mode_token_mismatch_is_not_rejected_and_is_recorded(): void
    {
        config(['mcp.resource_enforcement' => 'log']);
        $client = $this->createClient();
        $issued = $this->issueCode($client);

        $this->formToken($this->codeParams($client, $issued['code'], $issued['verifier']), $this->resourceParam('https://example.com/other'))
            ->assertOk();

        $log = $this->resourceLogs()->last();
        $this->assertSame('mismatch', $log->result);
        $this->assertSame('https://example.com/other', $log->detail);
    }

    public function test_log_detail_drops_control_characters_and_is_limited_to_255_characters(): void
    {
        config(['mcp.resource_enforcement' => 'log']);
        $client = $this->createClient();
        Http::fake();

        $value = 'https://example.com/'.str_repeat('a', 300)."\x01\x7F";
        $this->authorizeRaw($client, $this->resourceParam($value))->assertRedirect(route('login'));

        $detail = (string) $this->resourceLogs()->last()->detail;
        $this->assertSame(255, mb_strlen($detail));
        $this->assertStringNotContainsString("\x01", $detail);
        $this->assertStringNotContainsString("\x7F", $detail);
    }

    public function test_unsent_resource_writes_no_record(): void
    {
        config(['mcp.resource_enforcement' => 'log']);
        $client = $this->createClient();
        Http::fake();

        $this->authorizeRaw($client, '')->assertRedirect(route('login'));
        $this->assertCount(0, $this->resourceLogs());
    }

    public function test_off_mode_does_nothing(): void
    {
        config(['mcp.resource_enforcement' => 'off']);
        $client = $this->createClient();
        Http::fake();

        $this->authorizeRaw($client, $this->resourceParam('https://example.com/other'))->assertRedirect(route('login'));
        $this->assertCount(0, $this->resourceLogs());
    }

    public function test_an_unknown_mode_value_behaves_as_log_without_rejecting(): void
    {
        config(['mcp.resource_enforcement' => 'ENFORCE-please']);
        $client = $this->createClient();
        Http::fake();

        $this->authorizeRaw($client, $this->resourceParam('https://example.com/other'))->assertRedirect(route('login'));
        $this->assertSame('mismatch', $this->resourceLogs()->last()->result);
    }
}
