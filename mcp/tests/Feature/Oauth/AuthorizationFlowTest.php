<?php

namespace Tests\Feature\Oauth;

use App\Models\McpUser;
use App\Models\McpUserBackendToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Laravel\Passport\Passport;
use Tests\Concerns\DrivesOAuthFlow;
use Tests\TestCase;

/**
 * T02(フルフロー)・T03(PKCE・code再利用・redirect不一致)・承認ページ必須・クライアントごとの分離・
 * nonceのセッション由来・キャンセル。
 */
class AuthorizationFlowTest extends TestCase
{
    use DrivesOAuthFlow, RefreshDatabase;

    public function test_full_flow_pre_registered_client_authorize_login_callback_resume_token(): void
    {
        $client = $this->createClient();
        $pkce = $this->pkce();
        $this->fakeExchange();

        // 1. 未ログインの /oauth/authorize は login ルートへ。
        $this->authorize($this->authorizeQuery($client, $pkce['challenge']))->assertRedirect(route('login'));

        // 2. login はnonceを保存し、署名付きrequestを付けてフロントエンドの承認ページへ。契約どおりのclaims。
        $claims = $this->decodeLinkRequest($this->get('/oauth/login'));
        $this->assertSame('flow-office-mcp', $claims['iss']);
        $this->assertSame((string) $client->getKey(), $claims['client_id']);
        $this->assertSame('Test Claude', $claims['client_name']);
        $this->assertTrue($claims['verified']);
        $this->assertSame('claude.example', $claims['redirect_host']);
        $this->assertSame(array_keys(config('mcp.scopes')), $claims['scopes']);
        $this->assertContains('profile:self:read', $claims['scopes']);
        $this->assertGreaterThanOrEqual(32, strlen($claims['nonce']));
        $this->assertSame(route('oauth.link.callback'), $claims['callback']);
        $this->assertEqualsWithDelta(now()->addMinutes(10)->getTimestamp(), $claims['exp'], 5);

        // 3. フロントエンドからのcallback。backendの交換APIにはセッションのnonceとコードが渡る。
        $callback = $this->get('/oauth/link/callback?code=the-code');
        $callback->assertRedirect();
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/integrations/mcp-link/exchange')
            && $request->header('X-Mcp-Link-Secret')[0] === TestCase::LINK_SHARED_SECRET
            && $request['code'] === 'the-code'
            && $request['nonce'] === $claims['nonce']);

        // 4. (mcp_user, クライアント)単位でbackend連携トークンが暗号化保存される。
        $user = McpUser::query()->where('email', 'taro@example.com')->firstOrFail();
        $link = McpUserBackendToken::query()->where('mcp_user_id', $user->id)->where('passport_client_id', $client->getKey())->firstOrFail();
        $this->assertSame('backend-plain-token', $link->getPlainToken());
        $this->assertStringNotContainsString('backend-plain-token', $link->getRawOriginal('encrypted_token'));
        $this->assertEqualsCanonicalizing(['profile:self:read', 'attendance:self:read', 'attendance:self:clock'], $link->granted_scopes);
        $this->assertSame('integ-1', $link->integration_id);

        // 5. 元の /oauth/authorize へ戻ると、同意画面なしでコードが発行され、Webセッションは破棄される。
        $resumed = $this->get((string) $callback->headers->get('Location'));
        $params = $this->redirectParams($resumed);
        $this->assertStringStartsWith('https://claude.example/callback?', (string) $resumed->headers->get('Location'));
        $this->assertSame('state-xyz', $params['state']);
        $this->assertNotEmpty($params['code']);
        $this->assertFalse(Auth::guard('web')->check());

        // 6. トークン交換(S256)。
        $token = $this->exchangeCode($client, $params['code'], $pkce['verifier']);
        $token->assertOk()->assertJsonStructure(['token_type', 'expires_in', 'access_token', 'refresh_token']);
        $this->assertSame('Bearer', $token->json('token_type'));
        $this->assertSame(15 * 60, $token->json('expires_in'));
    }

    public function test_pkce_is_required_and_plain_or_missing_method_is_rejected(): void
    {
        $client = $this->createClient();
        $pkce = $this->pkce();

        // plain
        $plain = $this->authorize($this->authorizeQuery($client, $pkce['verifier'], ['code_challenge_method' => 'plain']));
        $plain->assertRedirectContains('https://claude.example/callback');
        $this->assertSame('invalid_request', $this->redirectParams($plain)['error']);

        // code_challenge_method 省略(league は plain 扱いにする)
        $omitted = $this->authorize($this->authorizeQuery($client, $pkce['verifier'], ['code_challenge_method' => null]));
        $this->assertSame('invalid_request', $this->redirectParams($omitted)['error']);

        // code_challenge なし(公開クライアントは league が直接エラーにする)
        $none = $this->authorize($this->authorizeQuery($client, $pkce['challenge'], ['code_challenge' => null, 'code_challenge_method' => null]));
        $none->assertStatus(400)->assertJson(['error' => 'invalid_request']);

        // 機密クライアント(code_challenge省略を league が許す場合)でも省略は拒否される。
        $confidential = app(\Laravel\Passport\ClientRepository::class)
            ->createAuthorizationCodeGrantClient('Confidential', ['https://conf.example/cb'], confidential: true, enableDeviceFlow: false);
        $conf = $this->authorize($this->authorizeQuery($confidential, $pkce['challenge'], ['redirect_uri' => 'https://conf.example/cb', 'code_challenge' => null, 'code_challenge_method' => null]));
        $this->assertSame('invalid_request', $this->redirectParams($conf)['error']);

        // 拒否されたリクエストでは承認ページ(login)へ進まない。
        $this->assertNull(session('url.intended'));
    }

    public function test_authorization_code_cannot_be_reused_and_redirect_uri_must_match(): void
    {
        $client = $this->createClient();
        $pkce = $this->pkce();
        $this->fakeExchange();

        $code = $this->redirectParams($this->authorizeThroughApprovalPage($this->authorizeQuery($client, $pkce['challenge'])))['code'];

        // redirect_uri 不一致(token交換時)
        $this->exchangeCode($client, $code, $pkce['verifier'], ['redirect_uri' => 'https://evil.example/callback'])->assertStatus(400);
        // 正しいverifierでも別のverifierは拒否
        $this->exchangeCode($client, $code, 'x'.$pkce['verifier'])->assertStatus(400);

        $this->exchangeCode($client, $code, $pkce['verifier'])->assertOk();
        // 再利用は拒否
        $reuse = $this->exchangeCode($client, $code, $pkce['verifier']);
        $reuse->assertStatus(400);
        $this->assertSame('invalid_grant', $reuse->json('error'));
    }

    public function test_unregistered_redirect_uri_is_not_followed_on_authorize(): void
    {
        $client = $this->createClient();
        $pkce = $this->pkce();

        $response = $this->authorize($this->authorizeQuery($client, $pkce['challenge'], ['redirect_uri' => 'https://evil.example/callback']));

        $response->assertStatus(401); // invalid_client: リダイレクトせず直接エラー
        $this->assertNull($response->headers->get('Location'));
    }

    public function test_every_authorization_goes_through_the_approval_page_and_consent_is_not_reused(): void
    {
        $clientA = $this->createClient(['https://a.example/cb'], 'Client A');
        $clientB = $this->createClient(['https://b.example/cb'], 'Client B');
        $this->fakeExchange();

        $a = $this->authorizeThroughApprovalPage($this->authorizeQuery($clientA, $this->pkce()['challenge']));
        $this->assertStringStartsWith('https://a.example/cb?', (string) $a->headers->get('Location'));
        $this->assertFalse(Auth::guard('web')->check());

        // 同じユーザー・別クライアントの2回目: Webセッションが残っておらず、再び login へ戻る(承認ページ必須)。
        $second = $this->authorize($this->authorizeQuery($clientB, $this->pkce()['challenge'], ['redirect_uri' => 'https://b.example/cb']));
        $second->assertRedirect(route('login'));

        // 同じクライアントでも、承認ページを通らずにコードは発行されない(トークンがあっても同意を使い回さない)。
        $again = $this->authorize($this->authorizeQuery($clientA, $this->pkce()['challenge'], ['redirect_uri' => 'https://a.example/cb']));
        $again->assertRedirect(route('login'));
    }

    public function test_a_logged_in_session_without_the_one_time_consent_flag_is_treated_as_guest(): void
    {
        $client = $this->createClient();
        $user = McpUser::query()->create(['email' => 'stale@example.com']);
        $this->actingAs($user, 'web');

        $response = $this->authorize($this->authorizeQuery($client, $this->pkce()['challenge']));

        $response->assertRedirect(route('login'));
        $this->assertFalse(Auth::guard('web')->check());
    }

    public function test_one_user_two_clients_keep_separate_tokens_and_granted_scopes(): void
    {
        $clientA = $this->createClient(['https://a.example/cb'], 'Client A');
        $clientB = $this->createClient(['https://b.example/cb'], 'Client B');

        $this->fakeExchange(scopes: ['profile:self:read', 'attendance:self:read'], token: 'token-for-a', integrationId: 'integ-a');
        $this->authorizeThroughApprovalPage($this->authorizeQuery($clientA, $this->pkce()['challenge']));

        $this->fakeExchange(scopes: ['profile:self:read', 'attendance:self:clock'], token: 'token-for-b', integrationId: 'integ-b');
        $this->authorizeThroughApprovalPage($this->authorizeQuery($clientB, $this->pkce()['challenge'], ['redirect_uri' => 'https://b.example/cb']));

        $this->assertSame(1, McpUser::query()->count());
        $this->assertSame(2, McpUserBackendToken::query()->count());

        $a = McpUserBackendToken::query()->where('passport_client_id', $clientA->getKey())->firstOrFail();
        $b = McpUserBackendToken::query()->where('passport_client_id', $clientB->getKey())->firstOrFail();
        $this->assertSame('token-for-a', $a->getPlainToken());
        $this->assertSame('token-for-b', $b->getPlainToken());
        $this->assertEqualsCanonicalizing(['profile:self:read', 'attendance:self:read'], $a->granted_scopes);
        $this->assertEqualsCanonicalizing(['profile:self:read', 'attendance:self:clock'], $b->granted_scopes);
    }

    public function test_nonce_comes_from_the_session_not_from_the_callback_query(): void
    {
        $client = $this->createClient();
        $this->fakeExchange();

        $this->authorize($this->authorizeQuery($client, $this->pkce()['challenge']))->assertRedirect(route('login'));
        $claims = $this->decodeLinkRequest($this->get('/oauth/login'));

        $this->get('/oauth/link/callback?code=abc&nonce=attacker-chosen-nonce')->assertRedirect();

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/integrations/mcp-link/exchange')
            && $request['nonce'] === $claims['nonce']
            && $request['nonce'] !== 'attacker-chosen-nonce');
    }

    public function test_callback_without_a_pending_authorization_is_rejected(): void
    {
        Http::fake();

        $this->get('/oauth/link/callback?code=abc')->assertStatus(400);

        Http::assertNothingSent();
        $this->assertSame(0, McpUser::query()->count());
    }

    public function test_expired_nonce_is_rejected(): void
    {
        $client = $this->createClient();
        Http::fake();

        $this->authorize($this->authorizeQuery($client, $this->pkce()['challenge']));
        $this->get('/oauth/login');
        $this->travel(11)->minutes();

        $this->get('/oauth/link/callback?code=abc')->assertStatus(400);

        Http::assertNothingSent();
    }

    public function test_cancel_returns_access_denied_to_the_validated_redirect_uri(): void
    {
        $client = $this->createClient();
        Http::fake();

        $this->authorize($this->authorizeQuery($client, $this->pkce()['challenge']))->assertRedirect(route('login'));
        $claims = $this->decodeLinkRequest($this->get('/oauth/login'));

        // クエリにredirect等を付けても使われない。戻り先はクライアントに登録された検証済みのredirect URI。
        $cancel = $this->get('/oauth/link/callback?error=access_denied&nonce='.$claims['nonce'].'&redirect=https://evil.example');

        $location = (string) $cancel->headers->get('Location');
        $this->assertStringStartsWith('https://claude.example/callback?', $location);
        $params = $this->redirectParams($cancel);
        $this->assertSame('access_denied', $params['error']);
        $this->assertSame('state-xyz', $params['state']);
        Http::assertNothingSent();
        $this->assertFalse(Auth::guard('web')->check());
    }

    public function test_failed_exchange_does_not_log_the_user_in_or_store_a_token(): void
    {
        $client = $this->createClient();
        Http::fake(['*/integrations/mcp-link/exchange' => Http::response(['message' => 'invalid'], 422)]);

        $this->authorize($this->authorizeQuery($client, $this->pkce()['challenge']));
        $this->get('/oauth/login');

        $this->get('/oauth/link/callback?code=bad')->assertStatus(400);

        $this->assertFalse(Auth::guard('web')->check());
        $this->assertSame(0, McpUserBackendToken::query()->count());
    }

    public function test_dcr_client_is_shown_as_unverified_to_the_approval_page(): void
    {
        config(['mcp.dcr_enabled' => true]);
        $client = $this->createClient(['https://dyn.example/cb'], 'Dynamic Client', dynamic: true);

        $this->authorize($this->authorizeQuery($client, $this->pkce()['challenge']));
        $claims = $this->decodeLinkRequest($this->get('/oauth/login'));

        $this->assertFalse($claims['verified']);
        $this->assertSame('Dynamic Client', $claims['client_name']);
    }

    public function test_login_without_an_authorization_request_is_rejected(): void
    {
        $this->get('/oauth/login')->assertStatus(400);
    }

    public function test_only_the_authorization_code_and_refresh_token_grants_are_enabled(): void
    {
        $client = $this->createClient();

        foreach (['client_credentials', 'password', 'urn:ietf:params:oauth:grant-type:device_code'] as $grant) {
            $this->postJson('/oauth/token', ['grant_type' => $grant, 'client_id' => (string) $client->getKey()])
                ->assertStatus(400)
                ->assertJson(['error' => 'unsupported_grant_type']);
        }

        $this->assertFalse(Passport::$deviceCodeGrantEnabled);
        $this->get('/oauth/device')->assertNotFound();
        $this->postJson('/oauth/device/code')->assertStatus(404);
    }
}
