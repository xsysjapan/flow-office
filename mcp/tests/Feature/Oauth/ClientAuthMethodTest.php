<?php

namespace Tests\Feature\Oauth;

use App\Http\Middleware\EnsureAdminSecret;
use App\Models\McpClient;
use App\OAuth\ClientRegistrar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\ClientRepository;
use Tests\Concerns\DrivesOAuthFlow;
use Tests\TestCase;

/**
 * トークンエンドポイントの認証方式(oauth_clients.token_endpoint_auth_method)の受け入れ条件
 * (docs/changesets/20261227-oauth-client-auth-method の acceptance 1・2・7・8・9・10の内部API部分)。
 * DCRの記録・置き換えは DynamicClientRegistrationTest(MCP_DCR_ENABLED が必要なため)で確かめる。
 */
class ClientAuthMethodTest extends TestCase
{
    use DrivesOAuthFlow, RefreshDatabase;

    private const REDIRECT = 'https://auth-method.example/callback';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    /** @return array{code: string, verifier: string} */
    private function authorizationCode(McpClient $client): array
    {
        $this->fakeExchange();
        $pkce = $this->pkce();
        $params = $this->redirectParams($this->authorizeThroughApprovalPage($this->authorizeQuery($client, $pkce['challenge'])));

        return ['code' => $params['code'], 'verifier' => $pkce['verifier']];
    }

    /** @return array{0: McpClient, 1: string} 機密クライアント(平文シークレット付き) */
    private function confidentialClient(): array
    {
        $created = app(ClientRepository::class)->createAuthorizationCodeGrantClient('Confidential auth', [self::REDIRECT], confidential: true, enableDeviceFlow: false);

        return [$created->refresh(), (string) $created->plainSecret];
    }

    /** Authorization: Basic で認可コードを交換する(本文に client_id・client_secret を入れない)。 */
    private function exchangeWithBasic(McpClient $client, string $code, string $verifier, string $secret): TestResponse
    {
        return $this->withHeaders(['Authorization' => 'Basic '.base64_encode($client->getKey().':'.$secret)])
            ->postJson('/oauth/token', [
                'grant_type' => 'authorization_code',
                'redirect_uri' => $client->redirect_uris[0],
                'code' => $code,
                'code_verifier' => $verifier,
            ]);
    }

    private function admin(): array
    {
        return [EnsureAdminSecret::HEADER => TestCase::ADMIN_SHARED_SECRET];
    }

    // --- 1: マイグレーションの既存行 ---

    public function test_migration_sets_none_for_clients_without_a_secret_and_basic_for_those_with_one(): void
    {
        $migration = require database_path('migrations/2026_12_27_000002_add_token_endpoint_auth_method_to_oauth_clients_table.php');
        $migration->down();

        $row = fn (string $id, ?string $secret) => [
            'id' => $id,
            'name' => $id,
            'secret' => $secret,
            'redirect_uris' => json_encode([self::REDIRECT]),
            'grant_types' => json_encode(['authorization_code', 'refresh_token']),
            'revoked' => false,
        ];
        DB::table('oauth_clients')->insert([
            $row('public-null', null),
            $row('public-empty', ''),
            $row('confidential', 'hashed-secret'),
        ]);

        $migration->up();

        $this->assertSame('none', DB::table('oauth_clients')->where('id', 'public-null')->value('token_endpoint_auth_method'));
        $this->assertSame('none', DB::table('oauth_clients')->where('id', 'public-empty')->value('token_endpoint_auth_method'));
        $this->assertSame('client_secret_basic', DB::table('oauth_clients')->where('id', 'confidential')->value('token_endpoint_auth_method'));
    }

    // --- 2: 登録(ClientRegistrar・CLI・管理内部API) ---

    public function test_registrar_stores_none_for_public_and_client_secret_basic_for_confidential(): void
    {
        $registrar = app(ClientRegistrar::class);

        $public = $registrar->register('Public', [self::REDIRECT], false);
        $confidential = $registrar->register('Confidential', [self::REDIRECT.'2'], true);

        $this->assertSame('none', $public->refresh()->token_endpoint_auth_method);
        $this->assertSame('client_secret_basic', $confidential->refresh()->token_endpoint_auth_method);
        $this->assertFalse($public->dynamically_registered);
    }

    public function test_cli_registration_stores_none(): void
    {
        $this->artisan('mcp:register-client', ['name' => 'Cli client', 'redirect_uri' => self::REDIRECT])->assertSuccessful();

        $client = McpClient::query()->where('name', 'Cli client')->firstOrFail();
        $this->assertSame('none', $client->token_endpoint_auth_method);
        $this->assertFalse($client->confidential());
    }

    public function test_admin_api_store_returns_and_stores_the_auth_method(): void
    {
        $public = $this->withHeaders($this->admin())->postJson('/internal/clients', [
            'name' => 'Admin public', 'redirect_uris' => [self::REDIRECT], 'is_confidential' => false,
        ])->assertStatus(201);
        $this->assertSame('none', $public->json('token_endpoint_auth_method'));

        $confidential = $this->withHeaders($this->admin())->postJson('/internal/clients', [
            'name' => 'Admin confidential', 'redirect_uris' => [self::REDIRECT.'2'], 'is_confidential' => true,
        ])->assertStatus(201);
        $this->assertSame('client_secret_basic', $confidential->json('token_endpoint_auth_method'));

        $list = $this->withHeaders($this->admin())->getJson('/internal/clients')->assertOk();
        $byName = collect($list->json('data'))->keyBy('name');
        $this->assertSame('none', $byName['Admin public']['token_endpoint_auth_method']);
        $this->assertSame('client_secret_basic', $byName['Admin confidential']['token_endpoint_auth_method']);
    }

    // --- 7: 公開クライアントに、シークレット(本文・Basic)を付けた要求は invalid_client ---

    public function test_public_client_sending_client_secret_in_the_body_is_rejected_as_invalid_client(): void
    {
        $client = $this->createClient([self::REDIRECT]);
        ['code' => $code, 'verifier' => $verifier] = $this->authorizationCode($client);

        $response = $this->exchangeCode($client, $code, $verifier, ['client_secret' => 'anything']);

        $response->assertStatus(401)->assertJson(['error' => 'invalid_client']);
        $this->assertArrayNotHasKey('access_token', $response->json());
    }

    public function test_public_client_sending_basic_authorization_is_rejected_as_invalid_client(): void
    {
        $client = $this->createClient([self::REDIRECT]);
        ['code' => $code, 'verifier' => $verifier] = $this->authorizationCode($client);

        $this->exchangeWithBasic($client, $code, $verifier, '')->assertStatus(401)->assertJson(['error' => 'invalid_client']);
    }

    public function test_public_client_sending_client_secret_on_refresh_is_rejected_and_client_id_only_still_works(): void
    {
        $client = $this->createClient([self::REDIRECT]);
        $tokens = $this->obtainTokens($client, ['attendance:self:read']);
        $this->fakeAccess();

        $this->postJson('/oauth/token', [
            'grant_type' => 'refresh_token',
            'refresh_token' => $tokens['refresh_token'],
            'client_id' => (string) $client->getKey(),
            'client_secret' => 'anything',
        ])->assertStatus(401)->assertJson(['error' => 'invalid_client']);

        // 同じ公開クライアントを client_id だけで更新できる(従来どおり)
        $this->postJson('/oauth/token', [
            'grant_type' => 'refresh_token',
            'refresh_token' => $tokens['refresh_token'],
            'client_id' => (string) $client->getKey(),
        ])->assertOk();
    }

    public function test_public_client_with_client_id_only_completes_the_exchange(): void
    {
        $client = $this->createClient([self::REDIRECT]);
        ['code' => $code, 'verifier' => $verifier] = $this->authorizationCode($client);

        $this->exchangeCode($client, $code, $verifier)->assertOk()->assertJsonStructure(['access_token', 'refresh_token']);
    }

    // --- 8: 機密クライアントは Basic・POST のどちらでも認証でき、誤り・無しは拒否 ---

    public function test_confidential_client_authenticates_with_basic(): void
    {
        [$client, $secret] = $this->confidentialClient();
        ['code' => $code, 'verifier' => $verifier] = $this->authorizationCode($client);

        $this->exchangeWithBasic($client, $code, $verifier, $secret)->assertOk()->assertJsonStructure(['access_token', 'refresh_token']);
    }

    public function test_confidential_client_authenticates_with_client_secret_in_the_body(): void
    {
        [$client, $secret] = $this->confidentialClient();
        ['code' => $code, 'verifier' => $verifier] = $this->authorizationCode($client);

        $this->exchangeCode($client, $code, $verifier, ['client_secret' => $secret])->assertOk()->assertJsonStructure(['access_token', 'refresh_token']);
    }

    public function test_confidential_client_with_a_wrong_secret_is_rejected_as_invalid_client_in_both_forms(): void
    {
        [$client] = $this->confidentialClient();
        ['code' => $code, 'verifier' => $verifier] = $this->authorizationCode($client);

        $this->exchangeWithBasic($client, $code, $verifier, 'wrong-secret')->assertStatus(401)->assertJson(['error' => 'invalid_client']);
        $this->exchangeCode($client, $code, $verifier, ['client_secret' => 'wrong-secret'])->assertStatus(401)->assertJson(['error' => 'invalid_client']);
    }

    public function test_confidential_client_without_a_secret_is_rejected_with_the_current_error(): void
    {
        // 現状の挙動を固定する(無しは invalid_request・400。仕様の「invalid_client」との差は変更セットで確認する)。
        [$client] = $this->confidentialClient();
        ['code' => $code, 'verifier' => $verifier] = $this->authorizationCode($client);

        $this->exchangeCode($client, $code, $verifier)->assertStatus(400)->assertJson(['error' => 'invalid_request']);
    }

    // --- 9: メタデータ ---

    public function test_metadata_advertises_the_three_auth_methods_and_the_supported_grants(): void
    {
        $metadata = $this->getJson('/.well-known/oauth-authorization-server')->assertOk()->json();

        $this->assertSame(['none', 'client_secret_basic', 'client_secret_post'], $metadata['token_endpoint_auth_methods_supported']);
        $this->assertSame(['authorization_code', 'refresh_token'], $metadata['grant_types_supported']);
        $this->assertSame(['S256'], $metadata['code_challenge_methods_supported']);
    }

    // --- 10: 内部API(mcp側の応答) ---

    public function test_admin_api_list_items_carry_token_endpoint_auth_method(): void
    {
        $this->createClient([self::REDIRECT], 'Public one');
        app(ClientRegistrar::class)->register('Confidential one', [self::REDIRECT.'3'], true);

        $data = collect($this->withHeaders($this->admin())->getJson('/internal/clients')->json('data'))->keyBy('name');

        $this->assertSame('none', $data['Public one']['token_endpoint_auth_method']);
        $this->assertSame('client_secret_basic', $data['Confidential one']['token_endpoint_auth_method']);
    }
}
