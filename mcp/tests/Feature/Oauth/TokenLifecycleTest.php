<?php

namespace Tests\Feature\Oauth;

use App\Models\McpUserBackendToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Laravel\Passport\Passport;
use Tests\Concerns\DrivesOAuthFlow;
use Tests\TestCase;

/**
 * T05: refresh・backendが401/403を返したときの失効。
 * 退職・無効化・連携停止(backendが401/403)で既存トークンが使えなくなり、5xx・タイムアウトでは失効しない。
 */
class TokenLifecycleTest extends TestCase
{
    use DrivesOAuthFlow, RefreshDatabase;

    private const SCOPES = ['attendance:self:read', 'attendance:self:clock'];

    private function refresh(string $refreshToken, \Laravel\Passport\Client $client): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/oauth/token', [
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshToken,
            'client_id' => (string) $client->getKey(),
        ]);
    }

    private function clockIn(string $accessToken): \Illuminate\Testing\TestResponse
    {
        return $this->mcpCall($accessToken, [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'clock_in', 'arguments' => (object) []],
        ]);
    }

    private function assertRevoked(string $clientId): void
    {
        $this->assertSame(0, Passport::token()->newQuery()->where('client_id', $clientId)->where('revoked', false)->count());
        $this->assertSame(0, Passport::refreshToken()->newQuery()->where('revoked', false)->count());
        $this->assertSame(0, McpUserBackendToken::query()->where('passport_client_id', $clientId)->count());
    }

    public function test_refresh_issues_new_tokens_and_the_old_refresh_token_cannot_be_reused(): void
    {
        $tokens = $this->obtainTokens($this->createClient(), self::SCOPES);
        $this->fakeAccess();

        $refreshed = $this->refresh($tokens['refresh_token'], $tokens['client']);
        $refreshed->assertOk();
        $this->assertNotSame($tokens['access_token'], $refreshed->json('access_token'));
        $this->assertNotSame($tokens['refresh_token'], $refreshed->json('refresh_token'));

        // 新しいアクセストークンでMCPを呼べる。
        $this->mcpCall($refreshed->json('access_token'), ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertOk();

        // 標準のローテーション: 使用済みのrefresh tokenは再利用できない。
        $this->refresh($tokens['refresh_token'], $tokens['client'])->assertStatus(400);
    }

    public function test_refresh_is_refused_and_tokens_are_revoked_when_backend_returns_401_or_403(): void
    {
        foreach ([401, 403] as $status) {
            $client = $this->createClient(['https://c'.$status.'.example/cb'], 'Client '.$status);
            $tokens = $this->obtainTokens($client, self::SCOPES);
            $this->fakeBackend(['*/access/me' => Http::response(['message' => 'no'], $status)]);

            $response = $this->refresh($tokens['refresh_token'], $client);

            $response->assertStatus(400);
            $this->assertSame('invalid_grant', $response->json('error'));
            $this->assertRevoked((string) $client->getKey());

            // 失効済みのアクセストークンはMCPで使えない。
            $this->mcpCall($tokens['access_token'], ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertStatus(401);
        }
    }

    public function test_refresh_is_not_blocked_by_backend_5xx_or_timeouts(): void
    {
        $tokens = $this->obtainTokens($this->createClient(), self::SCOPES);
        $this->fakeBackend(['*/access/me' => Http::response(['message' => 'boom'], 503)]);

        $this->refresh($tokens['refresh_token'], $tokens['client'])->assertOk();

        $tokens2 = $this->obtainTokens($this->createClient(['https://other.example/cb'], 'Other'), self::SCOPES, 'hanako@example.com', 'hanako-token');
        $this->fakeBackend(['*/access/me' => fn () => throw new ConnectionException('timeout')]);

        $this->refresh($tokens2['refresh_token'], $tokens2['client'])->assertOk();
    }

    public function test_expired_access_token_is_rejected(): void
    {
        $this->fakeAccess();

        // 既定のアクセストークンの有効期間は15分(Passport::tokensExpireIn)。
        $this->assertEquals(15 * 60, \Carbon\CarbonInterval::instance(Passport::tokensExpireIn())->totalSeconds);

        // 期限切れのトークン(JWTのexpが過去)は使えない。
        $expired = new \DateInterval('PT1S');
        $expired->invert = 1;
        Passport::tokensExpireIn($expired);
        $this->app->forgetInstance(\League\OAuth2\Server\AuthorizationServer::class);
        $other = $this->obtainTokens($this->createClient(), self::SCOPES);

        $this->mcpCall($other['access_token'], ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertStatus(401);
    }

    public function test_tool_call_with_backend_401_or_403_revokes_the_client_tokens_and_returns_401(): void
    {
        foreach ([401, 403] as $status) {
            $client = $this->createClient(['https://c'.$status.'.example/cb'], 'Client '.$status);
            $tokens = $this->obtainTokens($client, self::SCOPES, 'user'.$status.'@example.com', 'backend-token-'.$status);
            $this->fakeBackend([
                '*/access/me' => Http::response(['features' => ['attendance.clock', 'attendance.entry'], 'permissions' => ['attendance.read', 'attendance.update'], 'token_scopes' => ['attendance:self:clock', 'attendance:self:read', 'profile:self:read']], 200),
                '*/attendance/clock-in' => Http::response(['message' => 'Unauthenticated.'], $status),
            ]);

            $response = $this->clockIn($tokens['access_token']);

            $response->assertStatus(401);
            $this->assertStringContainsString('resource_metadata=', (string) $response->headers->get('WWW-Authenticate'));
            $this->assertRevoked((string) $client->getKey());
            // 失効後は同じトークンで何も呼べない。
            $this->clockIn($tokens['access_token'])->assertStatus(401);
        }
    }

    public function test_tools_list_with_backend_401_revokes_and_returns_401(): void
    {
        $tokens = $this->obtainTokens($this->createClient(), self::SCOPES);
        $this->fakeBackend(['*/access/me' => Http::response(['message' => 'Unauthenticated.'], 401)]);

        $this->mcpCall($tokens['access_token'], ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertStatus(401);

        $this->assertRevoked((string) $tokens['client']->getKey());
    }

    public function test_backend_5xx_or_timeout_during_a_tool_call_is_a_tool_error_and_does_not_revoke(): void
    {
        $tokens = $this->obtainTokens($this->createClient(), self::SCOPES);
        $access = Http::response(['features' => ['attendance.clock', 'attendance.entry'], 'permissions' => ['attendance.read', 'attendance.update'], 'token_scopes' => ['attendance:self:clock', 'attendance:self:read', 'profile:self:read']], 200);

        $this->fakeBackend(['*/access/me' => $access, '*/attendance/clock-in' => Http::response(['message' => 'server error'], 500)]);
        $this->clockIn($tokens['access_token'])->assertOk()->assertJsonPath('result.isError', true);

        $this->fakeBackend(['*/attendance/clock-in' => fn () => throw new ConnectionException('timeout')]);
        $this->clockIn($tokens['access_token'])->assertOk()->assertJsonPath('result.isError', true);

        $this->assertSame(1, McpUserBackendToken::query()->count());
        $this->assertGreaterThan(0, Passport::token()->newQuery()->where('revoked', false)->count());

        $this->fakeBackend(['*/attendance/clock-in' => Http::response(['id' => 1], 201)]);
        $this->clockIn($tokens['access_token'])->assertOk()->assertJsonPath('result.isError', false);
    }

    public function test_revocation_only_affects_the_rejected_client_of_the_same_user(): void
    {
        $clientA = $this->createClient(['https://a.example/cb'], 'Client A');
        $clientB = $this->createClient(['https://b.example/cb'], 'Client B');
        $a = $this->obtainTokens($clientA, self::SCOPES, 'taro@example.com', 'token-a');
        $b = $this->obtainTokens($clientB, self::SCOPES, 'taro@example.com', 'token-b');

        // クライアントAの連携トークンだけをbackendが拒否する。
        $this->fakeBackend([
            '*/access/me' => function ($request) {
                return $request->hasHeader('Authorization', 'Bearer token-a')
                    ? Http::response(['message' => 'Unauthenticated.'], 401)
                    : Http::response(['features' => ['attendance.clock', 'attendance.entry'], 'permissions' => ['attendance.read', 'attendance.update'], 'token_scopes' => ['attendance:self:clock', 'attendance:self:read', 'profile:self:read']], 200);
            },
            '*/attendance/clock-in' => Http::response(['id' => 1], 201),
        ]);

        $this->clockIn($a['access_token'])->assertStatus(401);
        $this->clockIn($b['access_token'])->assertOk()->assertJsonPath('result.isError', false);

        $this->assertSame(0, McpUserBackendToken::query()->where('passport_client_id', $clientA->getKey())->count());
        $this->assertSame(1, McpUserBackendToken::query()->where('passport_client_id', $clientB->getKey())->count());
    }
}
