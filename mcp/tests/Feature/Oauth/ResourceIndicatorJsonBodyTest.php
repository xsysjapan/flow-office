<?php

namespace Tests\Feature\Oauth;

use App\Models\McpAuditLog;
use App\OAuth\ResourceIndicator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\DrivesOAuthFlow;
use Tests\TestCase;

/**
 * /oauth/token の JSON本文(Content-Type: application/json)の resource 検査(RFC 8707)。
 * フォーム本文と同じ規則(enforce で不一致は invalid_target、log は記録のみ、refresh_token は拒否しない)を、
 * 文字列・文字列の配列・配列以外・空の各形で確かめる。JSONとして解釈できない本文は検査しない。
 *
 * 注: 実際のトークン発行(JSON本文の解釈)は Passport の仕様に従う。ここでは検査が拒否するか・記録するかだけを確かめ、
 * 検査を通った要求が invalid_target にならないことを見る。
 */
class ResourceIndicatorJsonBodyTest extends TestCase
{
    use DrivesOAuthFlow, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['mcp.resource_enforcement' => 'enforce']);
    }

    private function canonical(): string
    {
        return ResourceIndicator::resourceUri();
    }

    /** JSON本文でトークンリクエストを送る。 */
    private function jsonToken(array $body, ?string $rawBody = null): TestResponse
    {
        return $this->call('POST', '/oauth/token', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], $rawBody ?? json_encode($body));
    }

    private function refreshBody(string $clientId, string $refreshToken, array $extra = []): array
    {
        return ['grant_type' => 'refresh_token', 'refresh_token' => $refreshToken, 'client_id' => $clientId, ...$extra];
    }

    private function resourceLogs()
    {
        return McpAuditLog::query()->where('tool_name', 'oauth/resource')->orderBy('id')->get();
    }

    public function test_enforce_rejects_a_mismatched_string_resource_with_invalid_target_before_consuming_the_code(): void
    {
        $client = $this->createClient();
        $issued = $this->issueCodeForJson($client);

        $this->jsonToken([
            'grant_type' => 'authorization_code',
            'client_id' => (string) $client->getKey(),
            'redirect_uri' => $client->redirect_uris[0],
            'code' => $issued['code'],
            'code_verifier' => $issued['verifier'],
            'resource' => 'https://example.com/other',
        ])->assertStatus(400)->assertJson(['error' => 'invalid_target']);

        $this->assertSame('mismatch', $this->resourceLogs()->last()->result);
    }

    public function test_enforce_rejects_when_any_entry_of_a_resource_array_is_wrong_empty_or_not_a_string(): void
    {
        $client = $this->createClient();
        $canonical = $this->canonical();

        foreach ([
            [$canonical, 'https://example.com/other'],
            [],
            [123],
            [null],
            [['nested' => $canonical]],
        ] as $resource) {
            $this->jsonToken([
                'grant_type' => 'authorization_code',
                'client_id' => (string) $client->getKey(),
                'code' => 'no-such-code',
                'resource' => $resource,
            ])->assertStatus(400)->assertJson(['error' => 'invalid_target']);
        }
    }

    public function test_enforce_rejects_a_non_string_scalar_and_an_empty_string(): void
    {
        $client = $this->createClient();

        foreach ([123, true, null, ''] as $resource) {
            $this->jsonToken([
                'grant_type' => 'authorization_code',
                'client_id' => (string) $client->getKey(),
                'resource' => $resource,
            ])->assertStatus(400)->assertJson(['error' => 'invalid_target']);
        }
    }

    public function test_an_equivalent_resource_in_json_is_not_rejected_by_the_check(): void
    {
        $client = $this->createClient();

        foreach ([$this->canonical().'/', [$this->canonical()], [$this->canonical(), $this->canonical().'/']] as $resource) {
            $response = $this->jsonToken([
                'grant_type' => 'authorization_code',
                'client_id' => (string) $client->getKey(),
                'code' => 'no-such-code',
                'resource' => $resource,
            ]);

            $this->assertNotSame('invalid_target', $response->json('error'));
        }

        $this->assertSame(['match', 'match', 'match'], $this->resourceLogs()->pluck('result')->all());
    }

    public function test_log_mode_records_a_json_mismatch_and_never_rejects(): void
    {
        config(['mcp.resource_enforcement' => 'log']);
        $client = $this->createClient();

        $response = $this->jsonToken([
            'grant_type' => 'authorization_code',
            'client_id' => (string) $client->getKey(),
            'code' => 'no-such-code',
            'resource' => 'https://example.com/other',
        ]);

        $this->assertNotSame('invalid_target', $response->json('error'));
        $log = $this->resourceLogs()->last();
        $this->assertSame('mismatch', $log->result);
        $this->assertSame('https://example.com/other', $log->detail);
        $this->assertSame((string) $client->getKey(), $log->client_id);
    }

    public function test_refresh_token_json_mismatch_is_recorded_but_never_rejected_even_in_enforce(): void
    {
        $client = $this->createClient();

        $response = $this->jsonToken($this->refreshBody((string) $client->getKey(), 'not-a-real-token', ['resource' => 'https://example.com/other']));

        $this->assertNotSame('invalid_target', $response->json('error'));
        $this->assertSame('mismatch', $this->resourceLogs()->last()->result);
    }

    public function test_json_without_a_resource_is_not_checked(): void
    {
        $client = $this->createClient();

        $this->jsonToken($this->refreshBody((string) $client->getKey(), 'not-a-real-token'));

        $this->assertCount(0, $this->resourceLogs());
    }

    public function test_an_invalid_json_body_is_passed_through_without_inspection(): void
    {
        $client = $this->createClient();

        $response = $this->jsonToken([], '{"grant_type":"refresh_token","resource":');

        $this->assertNotSame('invalid_target', $response->json('error'));
        $this->assertCount(0, $this->resourceLogs());
    }

    /** @return array{code: string, verifier: string} */
    private function issueCodeForJson(\App\Models\McpClient $client): array
    {
        $this->fakeExchange();
        $pkce = $this->pkce();
        $params = $this->redirectParams($this->authorizeThroughApprovalPage($this->authorizeQuery($client, $pkce['challenge'])));

        return ['code' => $params['code'], 'verifier' => $pkce['verifier']];
    }
}
