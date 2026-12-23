<?php

namespace Tests\Feature\Oauth;

use App\Http\Middleware\EnsureAdminSecret;
use App\Models\McpClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\DrivesOAuthFlow;
use Tests\TestCase;

/**
 * 管理内部APIで登録したクライアントで、認可コード+PKCEのフルフローが通ること(公開・機密の両方)。
 * 機密は /oauth/token に client_secret を付ける。
 */
class AdminRegisteredClientFlowTest extends TestCase
{
    use DrivesOAuthFlow, RefreshDatabase;

    private const REDIRECT = 'https://admin-flow.example/callback';

    public function test_public_client_registered_by_the_admin_api_completes_the_flow_with_pkce(): void
    {
        $client = $this->registerThroughAdminApi(confidential: false);
        $this->fakeExchange();

        $pkce = $this->pkce();
        $params = $this->redirectParams($this->authorizeThroughApprovalPage($this->authorizeQuery($client, $pkce['challenge'])));
        $token = $this->exchangeCode($client, $params['code'], $pkce['verifier']);

        $token->assertOk()->assertJsonStructure(['token_type', 'expires_in', 'access_token', 'refresh_token']);
    }

    public function test_confidential_client_registered_by_the_admin_api_completes_the_flow_with_secret_and_pkce(): void
    {
        $client = $this->registerThroughAdminApi(confidential: true, secret: $secret);
        $this->fakeExchange();

        $pkce = $this->pkce();
        $params = $this->redirectParams($this->authorizeThroughApprovalPage($this->authorizeQuery($client, $pkce['challenge'])));

        // シークレットなしの交換は拒否される
        $without = $this->exchangeCode($client, $params['code'], $pkce['verifier']);
        $without->assertStatus(400);
        $this->assertArrayNotHasKey('access_token', $without->json());

        $token = $this->exchangeCode($client, $params['code'], $pkce['verifier'], ['client_secret' => $secret]);
        $token->assertOk()->assertJsonStructure(['token_type', 'expires_in', 'access_token', 'refresh_token']);
    }

    /** @return McpClient 作成されたクライアント(client_secret は $secret に入る) */
    private function registerThroughAdminApi(bool $confidential, ?string &$secret = null): McpClient
    {
        $response = $this->withHeaders([EnsureAdminSecret::HEADER => TestCase::ADMIN_SHARED_SECRET])->postJson('/internal/clients', [
            'name' => 'Admin made', 'redirect_uris' => [self::REDIRECT], 'is_confidential' => $confidential,
        ])->assertStatus(201);

        $secret = $response->json('client_secret');

        return McpClient::query()->findOrFail($response->json('client_id'));
    }
}
