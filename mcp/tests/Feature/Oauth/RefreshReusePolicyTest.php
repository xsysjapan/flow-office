<?php

namespace Tests\Feature\Oauth;

use App\Models\OauthRefreshAttempt;
use App\Mcp\Support\TokenRevoker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\DrivesOAuthFlow;
use Tests\TestCase;

/**
 * 接続先のリフレッシュトークンの更新方式(backendの /access/me の refresh_token_policy)による、公開クライアントの毎回更新の有無
 * (docs/changesets/20261227-trusted-destination の決定事項12・受け入れ条件12・13)。
 * reuse の公開クライアントは機密と同じく固定。rotate・null・不明な値は従来どおり毎回更新して再利用を検知する。
 */
class RefreshReusePolicyTest extends TestCase
{
    use DrivesOAuthFlow, RefreshDatabase;

    private const SCOPES = ['attendance:self:read', 'attendance:self:clock'];

    /** /access/me の応答に refresh_token_policy を載せる(null なら項目を載せない)。 */
    private function fakeAccessWithPolicy(?string $policy): void
    {
        $this->fakeBackend(['*/access/me' => function () use ($policy) {
            $body = [
                'features' => ['attendance'],
                'permissions' => ['attendance.read'],
                'token_scopes' => $this->linkedTokenScopes ?? array_keys(config('mcp.scopes')),
            ];
            if ($policy !== null) {
                $body['refresh_token_policy'] = $policy;
            }

            return Http::response($body, 200);
        }]);
    }

    private function refresh(string $refreshToken, string $clientId, array $extra = []): TestResponse
    {
        return $this->postJson('/oauth/token', [
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshToken,
            'client_id' => $clientId,
            ...$extra,
        ]);
    }

    private function rowOf(string $id): \Laravel\Passport\RefreshToken
    {
        return Passport::refreshToken()->newQuery()->whereKey($id)->firstOrFail();
    }

    /** @return \Illuminate\Support\Collection<int, \Laravel\Passport\RefreshToken> */
    private function refreshRowsOf(string $clientId)
    {
        $accessIds = Passport::token()->newQuery()->where('client_id', $clientId)->select('id');

        return Passport::refreshToken()->newQuery()->whereIn('access_token_id', $accessIds)->get();
    }

    private function firstRowOf(string $clientId): \Laravel\Passport\RefreshToken
    {
        $rows = $this->refreshRowsOf($clientId);
        $this->assertCount(1, $rows);

        return $rows[0];
    }

    private function accessTokenIdOf(string $jwt): string
    {
        $payload = json_decode((string) base64_decode(strtr(explode('.', $jwt)[1], '-_', '+/')), true);

        return (string) $payload['jti'];
    }

    /** 有効期限が過去のリフレッシュトークンを発行する(TTL は発行時の AuthorizationServer に入る)。 */
    private function obtainExpiredTokens(\Laravel\Passport\Client $client): array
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

    public function test_a_reuse_public_client_can_refresh_three_times_with_the_same_refresh_token(): void
    {
        $client = $this->createClient(['https://reuse-policy.example/cb'], 'Reuse policy');
        $tokens = $this->obtainTokens($client, self::SCOPES);
        $this->fakeAccessWithPolicy('reuse');
        $clientId = (string) $client->getKey();
        $first = $this->firstRowOf($clientId);
        $expiresAt = $first->expires_at;

        $accessTokens = [$tokens['access_token']];
        for ($i = 0; $i < 3; $i++) {
            $refreshed = $this->refresh($tokens['refresh_token'], $clientId)->assertOk();
            // 応答の refresh_token は受け取った文字列と同じ(固定)。
            $this->assertSame($tokens['refresh_token'], $refreshed->json('refresh_token'));
            $accessTokens[] = $refreshed->json('access_token');
        }

        // 発行したアクセストークンは全て別物で、以前のものも期限まで有効のまま。
        $this->assertCount(4, array_unique($accessTokens));
        $ids = array_map(fn (string $jwt) => $this->accessTokenIdOf($jwt), $accessTokens);
        foreach ($ids as $id) {
            $this->assertFalse((bool) Passport::token()->newQuery()->whereKey($id)->value('revoked'));
        }

        // 行は使用済みにならず、後継も作らず、有効期限も延びない。
        $row = $this->rowOf($first->id);
        $this->assertFalse((bool) $row->revoked);
        $this->assertNull($row->used_at);
        $this->assertNull($row->revoked_reason);
        $this->assertEquals($expiresAt, $row->expires_at);
        $this->assertCount(1, $this->refreshRowsOf($clientId));
        $this->assertSame(0, Passport::refreshToken()->newQuery()->where('revoked_reason', 'reuse_detected')->count());
    }

    public function test_a_reuse_public_client_attempts_are_recorded_as_active_without_a_new_token_ref(): void
    {
        $client = $this->createClient(['https://reuse-attempts.example/cb'], 'Reuse attempts');
        $tokens = $this->obtainTokens($client, self::SCOPES);
        $this->fakeAccessWithPolicy('reuse');
        $clientId = (string) $client->getKey();

        for ($i = 0; $i < 2; $i++) {
            $this->refresh($tokens['refresh_token'], $clientId)->assertOk();
        }

        $attempts = OauthRefreshAttempt::query()->orderBy('id')->get();
        $this->assertCount(2, $attempts);
        foreach ($attempts as $attempt) {
            $this->assertSame('success', $attempt->outcome);
            $this->assertSame('active', $attempt->presented_state);
            $this->assertNull($attempt->new_token_ref);
        }
    }

    public function test_a_reuse_public_client_keeps_the_old_access_token_valid_until_expiry(): void
    {
        $client = $this->createClient(['https://reuse-old-access.example/cb'], 'Reuse old access');
        $tokens = $this->obtainTokens($client, self::SCOPES);
        $this->fakeAccessWithPolicy('reuse');
        $clientId = (string) $client->getKey();

        $this->refresh($tokens['refresh_token'], $clientId)->assertOk();

        $this->assertFalse((bool) Passport::token()->newQuery()->whereKey($this->accessTokenIdOf($tokens['access_token']))->value('revoked'));
        $this->mcpCall($tokens['access_token'], ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertOk();
    }

    /** @return array<string, array{?string}> 毎回更新の扱い(rotate・項目なし・不明な値) */
    public static function rotatingPolicies(): array
    {
        return [
            'rotate' => ['rotate'],
            '項目なし' => [null],
            '不明な値は rotate' => ['whatever'],
        ];
    }

    #[DataProvider('rotatingPolicies')]
    public function test_a_public_client_is_rotated_and_reuse_is_detected_unless_the_policy_is_reuse(?string $policy): void
    {
        $client = $this->createClient(['https://rotating-'.md5((string) $policy).'.example/cb'], 'Rotating');
        $tokens = $this->obtainTokens($client, self::SCOPES);
        $this->fakeAccessWithPolicy($policy);
        $clientId = (string) $client->getKey();
        $first = $this->firstRowOf($clientId);

        $refreshed = $this->refresh($tokens['refresh_token'], $clientId)->assertOk();
        $this->assertNotSame($tokens['refresh_token'], $refreshed->json('refresh_token'));
        $this->assertSame('rotated', $this->rowOf($first->id)->revoked_reason);

        // 毎回更新済みの旧トークンの再送は再利用として系列を失効する(従来どおり)。
        $this->refresh($tokens['refresh_token'], $clientId)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $this->assertSame(0, Passport::refreshToken()->newQuery()->where('revoked', false)->count());
        $this->refresh($refreshed->json('refresh_token'), $clientId)->assertStatus(400);
    }

    public function test_a_reuse_policy_does_not_detect_reuse_of_its_own_token(): void
    {
        $client = $this->createClient(['https://reuse-no-detect.example/cb'], 'Reuse no detect');
        $tokens = $this->obtainTokens($client, self::SCOPES);
        $this->fakeAccessWithPolicy('reuse');
        $clientId = (string) $client->getKey();

        // 同じトークンを何度使っても、再利用としては扱わない(系列は失効しない)。
        $this->refresh($tokens['refresh_token'], $clientId)->assertOk();
        $this->refresh($tokens['refresh_token'], $clientId)->assertOk();

        $this->assertSame(0, Passport::refreshToken()->newQuery()->where('revoked_reason', 'reuse_detected')->count());
        $this->assertSame(0, Passport::refreshToken()->newQuery()->where('revoked', true)->count());
    }

    public function test_a_reuse_public_client_is_refused_when_the_backend_link_is_gone_and_nothing_changes(): void
    {
        $client = $this->createClient(['https://reuse-gone.example/cb'], 'Reuse gone');
        $tokens = $this->obtainTokens($client, self::SCOPES);
        $this->fakeBackend(['*/access/me' => Http::response(['message' => 'Unauthenticated.'], 401)]);
        $clientId = (string) $client->getKey();
        $first = $this->firstRowOf($clientId);

        $this->refresh($tokens['refresh_token'], $clientId)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

        // 連携の失効(TokenRevoker)で行は失効するが、毎回更新はしていない(使用済みにしない・後継を作らない・アクセストークンはそのまま)。
        $row = $this->rowOf($first->id);
        $this->assertNull($row->used_at);
        $this->assertSame($first->access_token_id, $row->access_token_id);
        $this->assertCount(1, $this->refreshRowsOf($clientId));
    }

    public function test_a_reuse_public_client_with_an_expanded_scope_is_refused_and_nothing_changes(): void
    {
        $client = $this->createClient(['https://reuse-scope.example/cb'], 'Reuse scope');
        $tokens = $this->obtainTokens($client, self::SCOPES);
        $this->fakeAccessWithPolicy('reuse');
        $clientId = (string) $client->getKey();
        $first = $this->firstRowOf($clientId);

        $this->refresh($tokens['refresh_token'], $clientId, ['scope' => 'attendance:self:read attendance:self:clock profile:self:read'])
            ->assertStatus(400)
            ->assertJsonPath('error', 'invalid_scope');

        $row = $this->rowOf($first->id);
        $this->assertFalse((bool) $row->revoked);
        $this->assertSame($first->access_token_id, $row->access_token_id);
        $this->refresh($tokens['refresh_token'], $clientId)->assertOk();
    }

    public function test_a_reuse_public_client_refresh_token_past_its_expiry_is_refused_and_not_extended(): void
    {
        $client = $this->createClient(['https://reuse-expired.example/cb'], 'Reuse expired');
        $tokens = $this->obtainExpiredTokens($client);
        $this->fakeAccessWithPolicy('reuse');
        $clientId = (string) $client->getKey();
        $first = $this->firstRowOf($clientId);

        $this->refresh($tokens['refresh_token'], $clientId)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

        $row = $this->rowOf($first->id);
        $this->assertFalse((bool) $row->revoked);
        $this->assertNull($row->used_at);
        $this->assertEquals($first->expires_at, $row->expires_at);
    }

    public function test_a_reuse_public_client_whose_connection_was_revoked_is_refused(): void
    {
        $client = $this->createClient(['https://reuse-revoked.example/cb'], 'Reuse revoked');
        $tokens = $this->obtainTokens($client, self::SCOPES);
        $this->fakeAccessWithPolicy('reuse');
        $clientId = (string) $client->getKey();
        $userId = (int) Passport::token()->newQuery()->where('client_id', $clientId)->value('user_id');

        app(TokenRevoker::class)->revoke($userId, $clientId);

        $this->refresh($tokens['refresh_token'], $clientId)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    }

    public function test_presenting_a_rotated_initial_row_of_a_reuse_client_still_detects_reuse_and_revokes_the_family(): void
    {
        $client = $this->createClient(['https://reuse-legacy.example/cb'], 'Reuse legacy');
        $tokens = $this->obtainTokens($client, self::SCOPES);
        $clientId = (string) $client->getKey();
        $first = $this->firstRowOf($clientId);

        // 接続先の設定が reuse になる前に、初代を毎回更新した状態を作る(従来どおり rotate で更新)。
        $this->fakeAccessWithPolicy('rotate');
        $refreshed = $this->refresh($tokens['refresh_token'], $clientId)->assertOk();

        // その後 reuse に変わり、毎回更新済みの初代を提示する。reuse の既定の扱いは適用せず、従来どおり系列を失効する。
        $this->fakeAccessWithPolicy('reuse');
        $this->refresh($tokens['refresh_token'], $clientId)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

        $this->assertSame(0, Passport::refreshToken()->newQuery()->where('revoked', false)->count());
        $this->assertSame('reuse_detected', $this->successorOf($first->id)->revoked_reason);
        $this->refresh($refreshed->json('refresh_token'), $clientId)->assertStatus(400);
    }

    private function successorOf(string $parentId): \Laravel\Passport\RefreshToken
    {
        $rows = Passport::refreshToken()->newQuery()->where('parent_id', $parentId)->get();
        $this->assertCount(1, $rows);

        return $rows[0];
    }
}
