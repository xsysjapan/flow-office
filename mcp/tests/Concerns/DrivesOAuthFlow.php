<?php

namespace Tests\Concerns;

use App\Models\McpClient;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * OAuth認可コード+PKCEのフルフロー(SSO承認を含む)を、フロントエンド・backend・AIクライアントを
 * 模擬して通すためのヘルパー。フロントエンドの承認ページはここで「署名付きrequestを検証して
 * callbackにcodeを付けて戻す」処理に置き換える。
 */
trait DrivesOAuthFlow
{
    use FakesBackend;

    /** @return array<string, string> */
    protected function authorizeQuery(McpClient $client, string $challenge, array $override = []): array
    {
        return array_filter([
            'response_type' => 'code',
            'client_id' => (string) $client->getKey(),
            'redirect_uri' => $client->redirect_uris[0],
            'scope' => 'mcp:use',
            'state' => 'state-xyz',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            ...$override,
        ], fn ($v) => $v !== null);
    }

    protected function authorize(array $query): TestResponse
    {
        return $this->get('/oauth/authorize?'.http_build_query($query));
    }

    /**
     * @return array<string, mixed> 署名付きrequest(JWT)のclaims
     */
    protected function decodeLinkRequest(TestResponse $loginResponse): array
    {
        $location = (string) $loginResponse->headers->get('Location');
        $this->assertStringStartsWith('https://frontend.test/flow-office/mcp-link?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        return (array) JWT::decode($query['request'], new Key(TestCase::LINK_REQUEST_KEY, 'HS256'));
    }

    protected function fakeExchange(string $email = 'taro@example.com', array $scopes = ['profile:self:read', 'attendance:self:read', 'attendance:self:clock'], string $token = 'backend-plain-token', string $integrationId = 'integ-1'): void
    {
        $this->fakeBackend(['*/integrations/mcp-link/exchange' => Http::response(['data' => [
            'token' => $token,
            'integration_id' => $integrationId,
            'email' => $email,
            'name' => 'Taro',
            'granted_scopes' => $scopes,
        ]], 200)]);
    }

    /**
     * 未ログインの /oauth/authorize → login → (フロント模擬) → callback?code= → 元の /oauth/authorize へ戻る、までを進め、
     * 最終的なクライアントへのリダイレクト(認可コード付き)のレスポンスを返す。
     */
    protected function authorizeThroughApprovalPage(array $query, string $code = 'one-time-code'): TestResponse
    {
        $first = $this->authorize($query);
        $first->assertRedirect(route('login'));

        $login = $this->get('/oauth/login');
        $claims = $this->decodeLinkRequest($login);
        $this->assertSame(route('oauth.link.callback'), $claims['callback']);

        $callback = $this->get('/oauth/link/callback?code='.$code);
        $callback->assertRedirect();
        $resumed = $this->get((string) $callback->headers->get('Location'));
        $resumed->assertRedirect();

        return $resumed;
    }

    /** @return array<string, string> */
    protected function redirectParams(TestResponse $response): array
    {
        parse_str((string) parse_url((string) $response->headers->get('Location'), PHP_URL_QUERY), $params);

        return $params;
    }

    protected function exchangeCode(McpClient $client, string $code, string $verifier, array $override = []): TestResponse
    {
        return $this->postJson('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => (string) $client->getKey(),
            'redirect_uri' => $client->redirect_uris[0],
            'code' => $code,
            'code_verifier' => $verifier,
            ...$override,
        ]);
    }

    /**
     * フルフローを通して、実際のBearerトークン(access・refresh)を得る。
     *
     * @param  string[]  $backendScopes  連携トークンの許可範囲(backendのtoken_scopes。/access/me の応答になる)
     * @return array{access_token: string, refresh_token: string, client: McpClient, verifier: string}
     */
    protected function obtainTokens(McpClient $client, array $backendScopes, string $email = 'taro@example.com', string $backendToken = 'backend-plain-token'): array
    {
        $this->fakeExchange(email: $email, scopes: ['profile:self:read', ...$backendScopes], token: $backendToken, integrationId: 'integ-'.$client->getKey());
        $this->linkedTokenScopes = array_values(array_unique(['profile:self:read', ...$backendScopes]));
        $pkce = $this->pkce();
        $params = $this->redirectParams($this->authorizeThroughApprovalPage($this->authorizeQuery($client, $pkce['challenge'])));
        $token = $this->exchangeCode($client, $params['code'], $pkce['verifier']);
        $token->assertOk();

        return [
            'access_token' => $token->json('access_token'),
            'refresh_token' => $token->json('refresh_token'),
            'client' => $client,
            'verifier' => $pkce['verifier'],
        ];
    }

    /** Bearerトークンで MCP エンドポイント(POST)を呼ぶ。apiガードのユーザー・scopedインスタンスのキャッシュはリクエストごとに捨てる(本番は1リクエスト1プロセス)。 */
    protected function mcpCall(string $accessToken, array $payload, array $headers = [], string $uri = '/'): TestResponse
    {
        app()->forgetScopedInstances();
        app('auth')->guard('api')->forgetUser();

        return $this->withHeaders(['Authorization' => 'Bearer '.$accessToken, ...$headers])->postJson($uri, $payload);
    }
}
