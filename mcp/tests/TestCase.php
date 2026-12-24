<?php

namespace Tests;

use App\Models\McpClient;
use App\Models\McpUser;
use App\Models\McpUserBackendToken;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;
use Symfony\Component\HttpFoundation\StreamedResponse;

abstract class TestCase extends BaseTestCase
{
    public const LINK_REQUEST_KEY = 'test-link-request-key-0123456789abcdef-0123456789';

    public const LINK_SHARED_SECRET = 'test-link-shared-secret';

    public const ADMIN_SHARED_SECRET = 'test-admin-shared-secret-0123456789';

    private static ?string $keyDir = null;

    /**
     * actingAsLinkedUser で与えた連携の許可範囲(backendの token_scopes。profile:self:read を含む)。
     * FakesBackend::fakeAccess が /access/me の応答に使う(明示の tokenScopes が無いとき)。
     *
     * @var string[]|null
     */
    protected ?array $linkedTokenScopes = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useTestOAuthKeys();

        config([
            'mcp.enabled' => true,
            'mcp.link_request_key' => self::LINK_REQUEST_KEY,
            'mcp.link_shared_secret' => self::LINK_SHARED_SECRET,
            'mcp.admin_shared_secret' => self::ADMIN_SHARED_SECRET,
            'mcp.frontend_link_url' => 'https://frontend.test/flow-office/mcp-link',
            'mcp.backend_api_base_url' => 'http://backend.test/api/',
        ]);
    }

    /** テスト用のOAuth署名鍵(Passport)。リポジトリの鍵(storage/oauth-*.key)には依存しない。 */
    private function useTestOAuthKeys(): void
    {
        if (self::$keyDir === null) {
            self::$keyDir = sys_get_temp_dir().'/flow-office-mcp-test-keys-'.getmypid();
            if (! is_dir(self::$keyDir)) {
                mkdir(self::$keyDir, 0700, true);
            }
            $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            openssl_pkey_export($key, $private);
            $public = openssl_pkey_get_details($key)['key'];
            file_put_contents(self::$keyDir.'/oauth-private.key', $private);
            file_put_contents(self::$keyDir.'/oauth-public.key', $public);
            chmod(self::$keyDir.'/oauth-private.key', 0600);
            chmod(self::$keyDir.'/oauth-public.key', 0600);
        }

        Passport::loadKeysFrom(self::$keyDir);
    }

    /**
     * 公開URLをサブパス付き(例: https://example.com/flow-office/mcp)にして検証したいとき。
     * 生成されるURL(issuer・resource・各エンドポイント・WWW-Authenticate)はAPP_URLに固定される。
     * テストのリクエスト自体は、APP_URL(強制ルートURL)の影響を避けるため http://localhost の完全なURLで送る
     * (本番ではWebサーバーがサブパスを剥がして内部パス '/' として渡す)。
     */
    protected function usePublicUrl(string $url): void
    {
        config(['app.url' => $url]);
        URL::forceRootUrl($url);
        URL::forceScheme(parse_url($url, PHP_URL_SCHEME));
    }

    /**
     * 事前登録クライアント(検証済み)を作る。DCR経由ではないので dynamically_registered=false。
     *
     * @param  string[]  $redirectUris
     */
    protected function createClient(array $redirectUris = ['https://claude.example/callback'], string $name = 'Test Claude', bool $dynamic = false): McpClient
    {
        $client = app(ClientRepository::class)
            ->createAuthorizationCodeGrantClient($name, $redirectUris, confidential: false, enableDeviceFlow: false);
        if ($dynamic) {
            $client->forceFill(['dynamically_registered' => true])->save();
        }

        return $client->refresh();
    }

    /**
     * Passportのトークンを持つユーザーとして、指定クライアントでMCPを呼べる状態にする(HTTPのBearer認証を省略する近道)。
     * backendの連携トークンも保存する。許可範囲は backend の token_scopes(/access/me)が正なので、
     * $scopes はこのテストの /access/me 応答(FakesBackend::fakeAccess)に使われる。
     *
     * @param  string[]  $scopes
     */
    protected function actingAsLinkedUser(array $scopes, ?McpClient $client = null, string $email = 'taro@example.com', ?string $backendToken = null): McpUser
    {
        $client ??= $this->createClient();
        $user = McpUser::query()->firstOrCreate(['email' => $email], ['display_name' => 'Taro']);
        $link = McpUserBackendToken::query()->firstOrNew([
            'mcp_user_id' => $user->getKey(),
            'passport_client_id' => (string) $client->getKey(),
        ]);
        $link->setPlainToken($backendToken ?? 'backend-token-'.$email.'-'.$client->getKey());
        $link->integration_id = 'integration-1';
        $link->save();

        $this->linkedTokenScopes = array_values(array_unique([...$scopes, 'profile:self:read']));

        Passport::actingAs($user, ['mcp:use'], 'api', $client);

        return $user;
    }

    /**
     * JSON-RPCの応答本文を配列で返す。execute_tools などはSSE(StreamedResponse)で返るため、
     * `data:` 行のJSON(最後のもの)を読む。
     *
     * @return array<string, mixed>
     */
    protected function rpcBody(TestResponse $response): array
    {
        if ($response->baseResponse instanceof StreamedResponse) {
            $messages = [];
            // /u: 非UTF-8モードの\R は継続バイト 0x85 も改行にしてしまい、日本語のJSONを壊すため。
            foreach (preg_split('/\R/u', $response->streamedContent()) as $line) {
                if (str_starts_with($line, 'data:')) {
                    $messages[] = json_decode(trim(substr($line, 5)), true);
                }
            }

            return (array) end($messages);
        }

        return (array) $response->json();
    }

    /** @return array{verifier: string, challenge: string} */
    protected function pkce(): array
    {
        $verifier = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');

        return [
            'verifier' => $verifier,
            'challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
        ];
    }
}
