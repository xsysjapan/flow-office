<?php

namespace Tests\Feature\Oauth;

use App\Mcp\Support\BackendLinkChecker;
use App\Mcp\Support\TokenRevoker;
use App\Models\McpAuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;
use Mockery;
use Tests\Concerns\DrivesOAuthFlow;
use Tests\TestCase;

/**
 * リフレッシュトークンの系列(family)・ローテーション・再利用検知・同時更新・失敗時の原子性
 * (docs/changesets/20261226-refresh-token-reuse-detection の受け入れ条件 1〜15)。
 * 理由コードと監査の記録は RefreshAuditTest で確かめる。
 */
class RefreshRotationTest extends TestCase
{
    use DrivesOAuthFlow, RefreshDatabase;

    private const SCOPES = ['attendance:self:read', 'attendance:self:clock'];

    private function refresh(string $refreshToken, string $clientId, array $extra = []): TestResponse
    {
        return $this->postJson('/oauth/token', [
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshToken,
            'client_id' => $clientId,
            ...$extra,
        ]);
    }

    /** @return \Illuminate\Database\Eloquent\Collection<int, \Laravel\Passport\RefreshToken> 指定クライアントのリフレッシュトークンの行 */
    private function refreshRowsOf(string $clientId)
    {
        $accessIds = Passport::token()->newQuery()->where('client_id', $clientId)->select('id');

        return Passport::refreshToken()->newQuery()->whereIn('access_token_id', $accessIds)->get();
    }

    private function rowOf(string $id): \Laravel\Passport\RefreshToken
    {
        return Passport::refreshToken()->newQuery()->whereKey($id)->firstOrFail();
    }

    /** 親のIDで引く後継の行(1つだけのはず)。 */
    private function successorOf(string $parentId): \Laravel\Passport\RefreshToken
    {
        $rows = Passport::refreshToken()->newQuery()->where('parent_id', $parentId)->get();
        $this->assertCount(1, $rows, '後継は1つだけのはず');

        return $rows[0];
    }

    /** 認可コードの交換で発行される最初の行(テストでは1つだけ)。 */
    private function firstRowOf(string $clientId): \Laravel\Passport\RefreshToken
    {
        $rows = $this->refreshRowsOf($clientId);
        $this->assertCount(1, $rows);

        return $rows[0];
    }

    /**
     * 機密クライアントでフルフローを通し、トークンを得る(秘密つきの交換)。
     *
     * @return array{access_token: string, refresh_token: string, client: \Laravel\Passport\Client, secret: string}
     */
    private function obtainConfidentialTokens(): array
    {
        $created = app(ClientRepository::class)->createAuthorizationCodeGrantClient('Confidential', ['https://confidential.example/cb'], confidential: true, enableDeviceFlow: false);
        $secret = (string) $created->plainSecret;
        $client = $created->refresh();

        $this->fakeExchange(email: 'confidential@example.com', scopes: ['profile:self:read', ...self::SCOPES], token: 'confidential-backend-token', integrationId: 'integ-confidential');
        $this->linkedTokenScopes = array_values(array_unique(['profile:self:read', ...self::SCOPES]));
        $pkce = $this->pkce();
        $params = $this->redirectParams($this->authorizeThroughApprovalPage($this->authorizeQuery($client, $pkce['challenge'])));
        $token = $this->exchangeCode($client, $params['code'], $pkce['verifier'], ['client_secret' => $secret]);
        $token->assertOk();

        return [
            'access_token' => $token->json('access_token'),
            'refresh_token' => $token->json('refresh_token'),
            'client' => $client,
            'secret' => $secret,
        ];
    }

    /**
     * 有効期限が過去のリフレッシュトークンを発行する(league の期限判定は time() で、Carbon の travel は効かないため)。
     * TTLは発行時のAuthorizationServerに入るので、発行の前後で作り直す。
     */
    private function obtainExpiredRefreshTokens(\Laravel\Passport\Client $client): array
    {
        $past = new \DateInterval('P1D');
        $past->invert = 1;
        Passport::refreshTokensExpireIn($past);
        $this->app->forgetInstance(\League\OAuth2\Server\AuthorizationServer::class);

        $tokens = $this->obtainTokens($client, self::SCOPES);

        Passport::refreshTokensExpireIn(\Carbon\CarbonInterval::days(30));
        $this->app->forgetInstance(\League\OAuth2\Server\AuthorizationServer::class);

        return $tokens;
    }

    public function test_public_client_refresh_rotates_and_the_successor_stays_in_the_same_family(): void
    {
        $client = $this->createClient(['https://public-rotate.example/cb'], 'Public rotate');
        $tokens = $this->obtainTokens($client, self::SCOPES);
        $this->fakeAccess();
        $clientId = (string) $client->getKey();

        // 認可コードで発行した最初の行は、自分のIDを系列にする。
        $first = $this->firstRowOf($clientId);
        $this->assertSame($first->id, $first->family_id);
        $this->assertNull($first->parent_id);

        $refreshed = $this->refresh($tokens['refresh_token'], $clientId);
        $refreshed->assertOk();
        $this->assertNotSame($tokens['access_token'], $refreshed->json('access_token'));
        $this->assertNotSame($tokens['refresh_token'], $refreshed->json('refresh_token'));

        // 旧トークンは使用済み(失効・使用日時・理由 rotated)。旧アクセストークンも失効する。
        $old = $this->rowOf($first->id);
        $this->assertTrue((bool) $old->revoked);
        $this->assertNotNull($old->used_at);
        $this->assertSame('rotated', $old->revoked_reason);
        $this->assertTrue((bool) Passport::token()->newQuery()->whereKey($first->access_token_id)->value('revoked'));

        // 後継は同じ系列・親は旧トークン。
        $successor = $this->successorOf($first->id);
        $this->assertSame($first->id, $successor->family_id);
        $this->assertSame($first->id, $successor->parent_id);
        $this->assertFalse((bool) $successor->revoked);
        $this->assertNull($successor->used_at);
        $this->assertNull($successor->revoked_reason);
    }

    public function test_confidential_client_refresh_succeeds_with_client_authentication_and_keeps_the_same_refresh_token(): void
    {
        $tokens = $this->obtainConfidentialTokens();
        $this->fakeAccess();
        $clientId = (string) $tokens['client']->getKey();
        $first = $this->firstRowOf($clientId);

        $refreshed = $this->refresh($tokens['refresh_token'], $clientId, ['client_secret' => $tokens['secret']]);

        $refreshed->assertOk();
        $this->assertSame($tokens['refresh_token'], $refreshed->json('refresh_token'), '入れ替えないので受け取った値と同じ');
        $this->assertNotSame($tokens['access_token'], $refreshed->json('access_token'));
        // 行は使用済みにならない。後継も作らない。旧アクセストークンは失効する。
        $row = $this->rowOf($first->id);
        $this->assertFalse((bool) $row->revoked);
        $this->assertNull($row->used_at);
        $this->assertNull($row->revoked_reason);
        $this->assertCount(1, $this->refreshRowsOf($clientId));
        // 旧アクセストークンは失効させない(有効期限まで有効。並行・連続の更新で先の応答のトークンを失効させないため)。
        $this->assertFalse((bool) Passport::token()->newQuery()->whereKey($first->access_token_id)->value('revoked'));
    }

    /** 応答のアクセストークン(JWT)の jti(アクセストークンのID)。 */
    private function accessTokenIdOf(string $jwt): string
    {
        $payload = json_decode((string) base64_decode(strtr(explode('.', $jwt)[1], '-_', '+/')), true);

        return (string) $payload['jti'];
    }

    public function test_confidential_client_can_refresh_three_times_with_the_same_refresh_token_and_every_access_token_stays_valid_until_expiry(): void
    {
        $tokens = $this->obtainConfidentialTokens();
        $this->fakeAccess();
        $clientId = (string) $tokens['client']->getKey();
        $first = $this->firstRowOf($clientId);
        $expiresAt = $first->expires_at;

        $accessTokens = [$tokens['access_token']];
        for ($i = 0; $i < 3; $i++) {
            $refreshed = $this->refresh($tokens['refresh_token'], $clientId, ['client_secret' => $tokens['secret']])->assertOk();
            $this->assertSame($tokens['refresh_token'], $refreshed->json('refresh_token'));
            $accessTokens[] = $refreshed->json('access_token');
        }

        // 発行したアクセストークンは全て別物。以前のものも有効期限まで有効のまま(失効させない)。
        $this->assertCount(4, array_unique($accessTokens));
        $ids = array_map(fn (string $jwt) => $this->accessTokenIdOf($jwt), $accessTokens);
        $latest = array_pop($ids);
        foreach ($ids as $oldId) {
            $this->assertFalse((bool) Passport::token()->newQuery()->whereKey($oldId)->value('revoked'), '以前のアクセストークンも期限まで有効');
        }
        $this->assertFalse((bool) Passport::token()->newQuery()->whereKey($latest)->value('revoked'));
        $this->assertSame(4, Passport::token()->newQuery()->where('client_id', $clientId)->where('revoked', false)->count());

        // 行は最新のアクセストークンを指す。有効期限は延びない。
        $row = $this->rowOf($first->id);
        $this->assertSame($latest, $row->access_token_id);
        $this->assertFalse((bool) $row->revoked);
        $this->assertNull($row->used_at);
        $this->assertEquals($expiresAt, $row->expires_at);
        $this->assertCount(1, $this->refreshRowsOf($clientId));
    }

    public function test_confidential_client_refresh_with_basic_auth_and_a_wrong_secret_is_invalid_client_and_the_right_one_succeeds(): void
    {
        $tokens = $this->obtainConfidentialTokens();
        $this->fakeAccess();
        $clientId = (string) $tokens['client']->getKey();
        $first = $this->firstRowOf($clientId);
        $body = ['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token']];

        $this->withHeaders(['Authorization' => 'Basic '.base64_encode($clientId.':wrong-'.$tokens['secret'])])
            ->postJson('/oauth/token', $body)
            ->assertStatus(401)
            ->assertJsonPath('error', 'invalid_client');
        $this->assertNull($this->rowOf($first->id)->used_at);

        $this->withHeaders(['Authorization' => 'Basic '.base64_encode($clientId.':'.$tokens['secret'])])
            ->postJson('/oauth/token', $body)
            ->assertOk()
            ->assertJsonPath('refresh_token', $tokens['refresh_token']);
    }

    public function test_confidential_client_refresh_is_refused_when_the_backend_link_is_gone_and_nothing_changes(): void
    {
        $tokens = $this->obtainConfidentialTokens();
        $this->fakeBackend(['*/access/me' => Http::response(['message' => 'Unauthenticated.'], 401)]);
        $clientId = (string) $tokens['client']->getKey();
        $first = $this->firstRowOf($clientId);
        $accessId = $first->access_token_id;

        $this->refresh($tokens['refresh_token'], $clientId, ['client_secret' => $tokens['secret']])
            ->assertStatus(400)
            ->assertJsonPath('error', 'invalid_grant');

        // 連携の失効で拒否されても、入れ替えはしていない(旧アクセストークンもそのまま。行は失効の理由だけ残る)。
        $row = $this->rowOf($first->id);
        $this->assertSame($accessId, $row->access_token_id);
        $this->assertNull($row->used_at);
        $this->assertSame(0, Passport::refreshToken()->newQuery()->where('revoked_reason', 'reuse_detected')->count());
    }

    public function test_confidential_client_refresh_with_an_expanded_scope_is_refused_and_nothing_changes(): void
    {
        $tokens = $this->obtainConfidentialTokens();
        $this->fakeAccess();
        $clientId = (string) $tokens['client']->getKey();
        $first = $this->firstRowOf($clientId);

        $this->refresh($tokens['refresh_token'], $clientId, ['client_secret' => $tokens['secret'], 'scope' => 'attendance:self:read attendance:self:clock profile:self:read'])
            ->assertStatus(400)
            ->assertJsonPath('error', 'invalid_scope');

        $row = $this->rowOf($first->id);
        $this->assertFalse((bool) $row->revoked);
        $this->assertSame($first->access_token_id, $row->access_token_id);
        $this->refresh($tokens['refresh_token'], $clientId, ['client_secret' => $tokens['secret']])->assertOk();
    }

    public function test_confidential_client_refresh_token_past_its_expiry_is_refused_and_not_extended(): void
    {
        // 有効期限が過去のリフレッシュトークンを発行する(TTL は発行時の AuthorizationServer に入る)。
        $past = new \DateInterval('P1D');
        $past->invert = 1;
        Passport::refreshTokensExpireIn($past);
        $this->app->forgetInstance(\League\OAuth2\Server\AuthorizationServer::class);
        $tokens = $this->obtainConfidentialTokens();
        Passport::refreshTokensExpireIn(\Carbon\CarbonInterval::days(30));
        $this->app->forgetInstance(\League\OAuth2\Server\AuthorizationServer::class);

        $this->fakeAccess();
        $clientId = (string) $tokens['client']->getKey();
        $first = $this->firstRowOf($clientId);

        $this->refresh($tokens['refresh_token'], $clientId, ['client_secret' => $tokens['secret']])
            ->assertStatus(400)
            ->assertJsonPath('error', 'invalid_grant');

        $row = $this->rowOf($first->id);
        $this->assertFalse((bool) $row->revoked);
        $this->assertNull($row->used_at);
        $this->assertEquals($first->expires_at, $row->expires_at);
    }

    public function test_confidential_client_concurrent_refreshes_with_the_same_token_both_succeed(): void
    {
        $tokens = $this->obtainConfidentialTokens();
        $this->fakeAccess();
        $clientId = (string) $tokens['client']->getKey();
        $first = $this->firstRowOf($clientId);
        $secret = ['client_secret' => $tokens['secret']];

        // 後続のリクエストが検証を終えてバックエンド確認をしている間に、先行のリクエストが同じトークンで更新する場面。
        $inner = false;
        $innerResponse = null;
        $checker = Mockery::mock(BackendLinkChecker::class);
        $checker->shouldReceive('check')->andReturnUsing(function () use (&$inner, &$innerResponse, $tokens, $clientId, $secret) {
            if (! $inner) {
                $inner = true;
                $innerResponse = $this->refresh($tokens['refresh_token'], $clientId, $secret);
            }

            return ['valid' => true, 'reason' => 'ok', 'status' => null, 'path' => null, 'refresh_token_policy' => null];
        });
        $this->app->instance(BackendLinkChecker::class, $checker);

        $outer = $this->refresh($tokens['refresh_token'], $clientId, $secret);

        // どちらも成功する(再利用にならない)。行は使用済みにならず、後継も作らない。
        $innerResponse->assertOk();
        $outer->assertOk();
        $this->assertSame($tokens['refresh_token'], $innerResponse->json('refresh_token'));
        $this->assertSame($tokens['refresh_token'], $outer->json('refresh_token'));
        $row = $this->rowOf($first->id);
        $this->assertFalse((bool) $row->revoked);
        $this->assertNull($row->used_at);
        $this->assertCount(1, $this->refreshRowsOf($clientId));
        // 先行の応答のアクセストークンは、後続の更新の後も有効(後続が失効させない)。行は後続の最新を指す。
        $this->assertFalse((bool) Passport::token()->newQuery()->whereKey($this->accessTokenIdOf($innerResponse->json('access_token')))->value('revoked'));
        $this->assertFalse((bool) Passport::token()->newQuery()->whereKey($this->accessTokenIdOf($outer->json('access_token')))->value('revoked'));
        $this->assertSame($this->accessTokenIdOf($outer->json('access_token')), $row->access_token_id);
    }

    public function test_revoking_a_confidential_connection_revokes_every_access_token_that_is_still_valid(): void
    {
        $tokens = $this->obtainConfidentialTokens();
        $this->fakeAccess();
        $clientId = (string) $tokens['client']->getKey();
        $refreshed = [
            $this->refresh($tokens['refresh_token'], $clientId, ['client_secret' => $tokens['secret']])->assertOk(),
            $this->refresh($tokens['refresh_token'], $clientId, ['client_secret' => $tokens['secret']])->assertOk(),
        ];
        // 入れ替えないので、以前のものも含めて3つのアクセストークンが有効のまま。
        $this->assertSame(3, Passport::token()->newQuery()->where('client_id', $clientId)->where('revoked', false)->count());
        $userId = (int) Passport::token()->newQuery()->where('client_id', $clientId)->value('user_id');

        app(TokenRevoker::class)->revoke($userId, $clientId);

        // 連携の失効で、このユーザー×クライアントの全アクセストークンと、未失効のリフレッシュトークンが失効する。
        $this->assertSame(0, Passport::token()->newQuery()->where('client_id', $clientId)->where('revoked', false)->count());
        foreach ([$tokens['access_token'], $refreshed[0]->json('access_token'), $refreshed[1]->json('access_token')] as $jwt) {
            $this->assertTrue((bool) Passport::token()->newQuery()->whereKey($this->accessTokenIdOf($jwt))->value('revoked'));
        }
        $this->assertSame(0, $this->refreshRowsOf($clientId)->where('revoked', false)->count());
        $this->refresh($tokens['refresh_token'], $clientId, ['client_secret' => $tokens['secret']])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $this->mcpCall($refreshed[1]->json('access_token'), ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertStatus(401);
    }

    public function test_confidential_client_presenting_a_rotated_legacy_row_is_refused_without_revoking_the_family(): void
    {
        $tokens = $this->obtainConfidentialTokens();
        $this->fakeAccess();
        $clientId = (string) $tokens['client']->getKey();
        $first = $this->firstRowOf($clientId);

        // 入れ替えを止める前に作られた行を再現する: 入れ替え済み(rotated)の旧行と、その後継(生きている)。
        $row = $this->rowOf($first->id);
        $successor = $row->replicate();
        $successor->id = (string) \Illuminate\Support\Str::uuid();
        $successor->family_id = $first->id;
        $successor->parent_id = $first->id;
        $successor->save();
        $row->forceFill(['revoked' => true, 'used_at' => now(), 'revoked_reason' => 'rotated'])->save();

        $this->refresh($tokens['refresh_token'], $clientId, ['client_secret' => $tokens['secret']])
            ->assertStatus(400)
            ->assertJsonPath('error', 'invalid_grant');

        // 系列は失効しない(後継は生きたまま。再利用の検知の理由は残らない)。
        $this->assertFalse((bool) $this->rowOf($successor->id)->revoked);
        $this->assertSame(0, Passport::refreshToken()->newQuery()->where('revoked_reason', 'reuse_detected')->count());
        $this->assertSame('refresh_token_revoked', \App\Models\OauthRefreshAttempt::query()->orderByDesc('id')->value('reason'));
    }

    public function test_confidential_refresh_attempts_are_logged_as_active_with_no_new_token_ref_and_the_same_token_ref(): void
    {
        $tokens = $this->obtainConfidentialTokens();
        $this->fakeAccess();
        $clientId = (string) $tokens['client']->getKey();
        $first = $this->firstRowOf($clientId);

        for ($i = 0; $i < 3; $i++) {
            $this->refresh($tokens['refresh_token'], $clientId, ['client_secret' => $tokens['secret']])->assertOk();
        }

        $attempts = \App\Models\OauthRefreshAttempt::query()->orderBy('id')->get();
        $this->assertCount(3, $attempts);
        $this->assertSame(1, $attempts->pluck('token_ref')->unique()->count(), '同じリフレッシュトークンの印が続く');
        foreach ($attempts as $attempt) {
            $this->assertSame(McpAuditLog::RESULT_SUCCESS, $attempt->outcome);
            $this->assertSame('active', $attempt->presented_state);
            $this->assertNull($attempt->new_token_ref);
            $this->assertSame($first->id, $attempt->family_id);
            $this->assertSame(0, $attempt->generation);
        }
    }

    public function test_confidential_client_refresh_without_or_with_a_wrong_secret_is_refused_and_the_token_is_untouched(): void
    {
        $tokens = $this->obtainConfidentialTokens();
        $this->fakeAccess();
        $clientId = (string) $tokens['client']->getKey();
        $first = $this->firstRowOf($clientId);

        // 認証情報なしは公開クライアントとして処理されず拒否される(invalid_request)。
        $this->refresh($tokens['refresh_token'], $clientId)->assertStatus(400)->assertJsonPath('error', 'invalid_request');
        // 誤った秘密は invalid_client。
        $this->refresh($tokens['refresh_token'], $clientId, ['client_secret' => 'wrong-'.$tokens['secret']])
            ->assertStatus(401)
            ->assertJsonPath('error', 'invalid_client');

        // 拒否では何も変わらない(使用済みにならない・系列は無傷)。
        $row = $this->rowOf($first->id);
        $this->assertFalse((bool) $row->revoked);
        $this->assertNull($row->used_at);
        $this->assertCount(1, $this->refreshRowsOf($clientId));

        // 正しい秘密なら、同じトークンで更新できる。
        $this->refresh($tokens['refresh_token'], $clientId, ['client_secret' => $tokens['secret']])->assertOk();
    }

    public function test_another_clients_refresh_token_is_refused_and_nothing_is_revoked(): void
    {
        $clientA = $this->createClient(['https://mismatch-a.example/cb'], 'Mismatch A');
        $clientB = $this->createClient(['https://mismatch-b.example/cb'], 'Mismatch B');
        $a = $this->obtainTokens($clientA, self::SCOPES, 'taro@example.com', 'token-a-mismatch');
        $this->fakeAccess();

        $this->refresh($a['refresh_token'], (string) $clientB->getKey())
            ->assertStatus(400)
            ->assertJsonPath('error', 'invalid_grant');

        $first = $this->firstRowOf((string) $clientA->getKey());
        $this->assertFalse((bool) $this->rowOf($first->id)->revoked);
        $this->assertNull($this->rowOf($first->id)->used_at);
        $this->refresh($a['refresh_token'], (string) $clientA->getKey())->assertOk();
    }

    public function test_expired_refresh_token_is_refused_without_changing_the_family(): void
    {
        $client = $this->createClient();
        $tokens = $this->obtainExpiredRefreshTokens($client);
        $this->fakeAccess();
        $clientId = (string) $client->getKey();

        $this->refresh($tokens['refresh_token'], $clientId)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

        $first = $this->firstRowOf($clientId);
        $this->assertFalse((bool) $first->revoked);
        $this->assertNull($first->used_at);
    }

    public function test_reusing_a_rotated_token_revokes_the_whole_family_including_the_successor(): void
    {
        $client = $this->createClient(['https://reuse.example/cb'], 'Reuse');
        $tokens = $this->obtainTokens($client, self::SCOPES);
        $this->fakeAccess();
        $clientId = (string) $client->getKey();
        $first = $this->firstRowOf($clientId);

        $refreshed = $this->refresh($tokens['refresh_token'], $clientId)->assertOk();

        // 入れ替え済みの旧トークンを再送する(直後の再送。猶予なし)。
        $this->refresh($tokens['refresh_token'], $clientId)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

        // 系列の全てのリフレッシュトークンと、紐づくアクセストークンが失効する。
        foreach ($this->refreshRowsOf($clientId) as $row) {
            $this->assertTrue((bool) $row->revoked);
        }
        $successor = $this->successorOf($first->id);
        $this->assertSame('reuse_detected', $successor->revoked_reason);
        $this->assertSame('rotated', $this->rowOf($first->id)->revoked_reason, '使用済みの行は rotated のまま残す');
        $this->assertSame(0, Passport::token()->newQuery()->where('client_id', $clientId)->where('revoked', false)->count());

        // 直前に発行された後継も使えない。その後継のアクセストークンでもMCPを呼べない。
        $this->refresh($refreshed->json('refresh_token'), $clientId)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $this->mcpCall($refreshed->json('access_token'), ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertStatus(401);
    }

    public function test_reusing_an_old_generation_revokes_all_later_generations(): void
    {
        $client = $this->createClient(['https://generations.example/cb'], 'Generations');
        $tokens = $this->obtainTokens($client, self::SCOPES);
        $this->fakeAccess();
        $clientId = (string) $client->getKey();
        $first = $this->firstRowOf($clientId);

        $second = $this->refresh($tokens['refresh_token'], $clientId)->assertOk();
        $third = $this->refresh($second->json('refresh_token'), $clientId)->assertOk();

        // 第1世代の旧トークンを再送すると、第2・第3世代まで全て失効する。
        $this->refresh($tokens['refresh_token'], $clientId)->assertStatus(400);

        $this->assertSame(0, Passport::refreshToken()->newQuery()->whereIn('access_token_id', Passport::token()->newQuery()->where('client_id', $clientId)->select('id'))->where('revoked', false)->count());
        $this->refresh($third->json('refresh_token'), $clientId)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $this->assertNotNull($this->rowOf($first->id)->used_at);
    }

    public function test_a_different_family_is_not_affected_by_a_reuse(): void
    {
        $clientA = $this->createClient(['https://family-a.example/cb'], 'Family A');
        $clientB = $this->createClient(['https://family-b.example/cb'], 'Family B');
        $a = $this->obtainTokens($clientA, self::SCOPES, 'taro@example.com', 'token-family-a');
        $b = $this->obtainTokens($clientB, self::SCOPES, 'taro@example.com', 'token-family-b');
        // 同じクライアントの別の接続(別の系列)も無傷であること。
        $aSecond = $this->obtainTokens($clientA, self::SCOPES, 'taro@example.com', 'token-family-a2');
        $this->fakeAccess();

        $this->refresh($a['refresh_token'], (string) $clientA->getKey())->assertOk();
        $this->refresh($a['refresh_token'], (string) $clientA->getKey())->assertStatus(400);

        // クライアントBの系列と、クライアントAの別の接続の系列は、そのまま更新できる。
        $this->refresh($b['refresh_token'], (string) $clientB->getKey())->assertOk();
        $this->refresh($aSecond['refresh_token'], (string) $clientA->getKey())->assertOk();
    }

    public function test_updating_the_same_row_twice_creates_only_one_successor(): void
    {
        $client = $this->createClient(['https://twice.example/cb'], 'Twice');
        $tokens = $this->obtainTokens($client, self::SCOPES);
        $this->fakeAccess();
        $clientId = (string) $client->getKey();
        $first = $this->firstRowOf($clientId);

        $this->refresh($tokens['refresh_token'], $clientId)->assertOk();
        $this->refresh($tokens['refresh_token'], $clientId)->assertStatus(400);

        // 同じ行からの後継は1つだけ。2回目は再利用として扱われ、その後継も失効している。
        $this->assertCount(1, Passport::refreshToken()->newQuery()->where('parent_id', $first->id)->get());
        $this->assertSame(0, Passport::refreshToken()->newQuery()->where('revoked', false)->count());
    }

    public function test_a_concurrent_refresh_with_the_same_token_creates_one_successor_and_the_follower_is_treated_as_reuse(): void
    {
        $client = $this->createClient(['https://concurrent.example/cb'], 'Concurrent');
        $tokens = $this->obtainTokens($client, self::SCOPES);
        $this->fakeAccess();
        $clientId = (string) $client->getKey();
        $first = $this->firstRowOf($clientId);

        // 後続のリクエストが検証を終えてバックエンド確認をしている間に、先行のリクエストが同じトークンで更新を
        // コミットする場面を再現する(後続はロックを取る前に「使用中」ではないと判定している)。
        $inner = false;
        $innerResponse = null;
        $checker = Mockery::mock(BackendLinkChecker::class);
        $checker->shouldReceive('check')->andReturnUsing(function () use (&$inner, &$innerResponse, $tokens, $clientId) {
            if (! $inner) {
                $inner = true;
                $innerResponse = $this->refresh($tokens['refresh_token'], $clientId);
            }

            return ['valid' => true, 'reason' => 'ok', 'status' => null, 'path' => null, 'refresh_token_policy' => null];
        });
        $this->app->instance(BackendLinkChecker::class, $checker);

        $outer = $this->refresh($tokens['refresh_token'], $clientId);

        $innerResponse->assertOk();
        $outer->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        // 後継は先行の1つだけ。後続は再利用として扱われ、系列(先行の後継を含む)が失効している。
        $this->assertCount(1, Passport::refreshToken()->newQuery()->where('parent_id', $first->id)->get());
        $this->assertSame(0, Passport::refreshToken()->newQuery()->where('revoked', false)->count());
        $this->assertSame(0, Passport::token()->newQuery()->where('client_id', $clientId)->where('revoked', false)->count());
    }

    public function test_a_failure_while_rotating_keeps_the_old_token_usable(): void
    {
        $client = $this->createClient(['https://rollback.example/cb'], 'Rollback');
        $tokens = $this->obtainTokens($client, self::SCOPES);
        $this->fakeAccess();
        $clientId = (string) $client->getKey();
        $first = $this->firstRowOf($clientId);
        $oldAccessId = $first->access_token_id;

        // 新しいアクセストークンの保存の途中で失敗させる。
        DB::unprepared("CREATE TRIGGER fail_access_insert BEFORE INSERT ON oauth_access_tokens BEGIN SELECT RAISE(ABORT, 'simulated failure'); END;");
        try {
            $this->refresh($tokens['refresh_token'], $clientId)->assertStatus(500);
        } finally {
            DB::unprepared('DROP TRIGGER fail_access_insert');
        }

        // 全体がロールバックされ、旧トークン(行・アクセストークン)は失効していない。後継も無い。
        $row = $this->rowOf($first->id);
        $this->assertFalse((bool) $row->revoked);
        $this->assertNull($row->used_at);
        $this->assertNull($row->revoked_reason);
        $this->assertFalse((bool) Passport::token()->newQuery()->whereKey($oldAccessId)->value('revoked'));
        $this->assertCount(1, $this->refreshRowsOf($clientId));

        // 同じトークンで再試行できる。
        $this->refresh($tokens['refresh_token'], $clientId)->assertOk();
    }

    public function test_a_legacy_active_row_without_a_family_gets_its_own_id_as_the_family_on_refresh(): void
    {
        $client = $this->createClient(['https://legacy.example/cb'], 'Legacy');
        $tokens = $this->obtainTokens($client, self::SCOPES);
        $this->fakeAccess();
        $clientId = (string) $client->getKey();

        $first = $this->firstRowOf($clientId);
        // 既存の行を再現する(系列の列が空。バックフィルはしない)。
        Passport::refreshToken()->newQuery()->update(['family_id' => null, 'parent_id' => null]);

        $this->refresh($tokens['refresh_token'], $clientId)->assertOk();

        $this->assertSame($first->id, $this->rowOf($first->id)->family_id);
        $this->assertSame($first->id, $this->successorOf($first->id)->family_id);
        $this->assertSame($first->id, $this->successorOf($first->id)->parent_id);
    }

    public function test_a_legacy_revoked_row_without_a_family_is_refused_and_does_not_revoke_the_later_generation(): void
    {
        $client = $this->createClient(['https://legacy-revoked.example/cb'], 'Legacy revoked');
        $tokens = $this->obtainTokens($client, self::SCOPES);
        $this->fakeAccess();
        $clientId = (string) $client->getKey();
        $first = $this->firstRowOf($clientId);

        $second = $this->refresh($tokens['refresh_token'], $clientId)->assertOk();

        // 既存の失効済みの行(系列なし・使用日時なし)を再現する。入れ替えかどうかは判別できない。
        Passport::refreshToken()->newQuery()->whereKey($first->id)->update(['family_id' => null, 'used_at' => null, 'revoked_reason' => null]);

        $this->refresh($tokens['refresh_token'], $clientId)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

        // 系列の失効は起きない(後継は生きたまま)。
        $this->assertFalse((bool) $this->successorOf($first->id)->revoked);
        $this->refresh($second->json('refresh_token'), $clientId)->assertOk();
    }

    public function test_a_scope_expansion_is_refused_before_anything_is_rotated(): void
    {
        $client = $this->createClient(['https://scope-expand.example/cb'], 'Scope expand');
        $tokens = $this->obtainTokens($client, self::SCOPES);
        $this->fakeAccess();
        $clientId = (string) $client->getKey();
        $first = $this->firstRowOf($clientId);

        $this->refresh($tokens['refresh_token'], $clientId, ['scope' => 'attendance:self:read attendance:self:clock profile:self:read'])
            ->assertStatus(400)
            ->assertJsonPath('error', 'invalid_scope');

        // 拒否では使用済みにならない。
        $row = $this->rowOf($first->id);
        $this->assertFalse((bool) $row->revoked);
        $this->assertNull($row->used_at);
        $this->refresh($tokens['refresh_token'], $clientId)->assertOk();
    }

    public function test_a_resend_after_a_backend_revocation_is_refused_without_a_family_revocation(): void
    {
        $client = $this->createClient(['https://backend-revoked.example/cb'], 'Backend revoked');
        $tokens = $this->obtainTokens($client, self::SCOPES);
        $this->fakeBackend(['*/access/me' => Http::response(['message' => 'Unauthenticated.'], 401)]);
        $clientId = (string) $client->getKey();
        $first = $this->firstRowOf($clientId);

        $this->refresh($tokens['refresh_token'], $clientId)->assertStatus(400);
        $this->assertSame('revoked_other', $this->rowOf($first->id)->revoked_reason);

        // 失効済みのトークンを再送しても、拒否されるだけ(再利用としての系列失効は起きない)。
        $this->refresh($tokens['refresh_token'], $clientId)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

        $this->assertSame(0, Passport::refreshToken()->newQuery()->where('revoked_reason', 'reuse_detected')->count());
        $this->assertNull($this->rowOf($first->id)->used_at);
        $this->assertSame(0, McpAuditLog::query()->where('tool_name', 'oauth/refresh')->where('detail', 'like', '%refresh_token_reuse_detected%')->count());
    }
}
