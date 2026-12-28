<?php

namespace Tests\Feature\Oauth;

use App\Models\McpAuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Client;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\DrivesOAuthFlow;
use Tests\TestCase;

/**
 * ブロック中・無効化中の連携のリフレッシュ。403の本文の refresh_token_policy(リフレッシュトークンの更新方式)に従って
 * リフレッシュトークンを毎回更新するか固定するかを決める。reuse は同じリフレッシュトークンで何度でも更新でき、rotate・項目なしは従来どおり毎回更新。
 * 停止の理由(client_blocked・integration_disabled)のどちらでも、更新自体は拒否しない。
 */
class BlockedRefreshPolicyTest extends TestCase
{
    use DrivesOAuthFlow, RefreshDatabase;

    private const SCOPES = ['attendance:self:read', 'attendance:self:clock'];

    /** backendの403(停止)の応答。refresh_token_policy は本文のトップレベル(null なら項目を載せる)。 */
    private function fakeStopped(string $errorCode, ?string $policy): void
    {
        $body = ['error_code' => $errorCode, 'message' => 'x', 'refresh_token_policy' => $policy];
        $this->fakeBackend(['*/access/me' => Http::response($body, 403)]);
    }

    private function refresh(string $refreshToken, Client $client): TestResponse
    {
        return $this->postJson('/oauth/token', [
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshToken,
            'client_id' => (string) $client->getKey(),
        ]);
    }

    /** @return array<string, array{string}> 停止の理由コード(本文の refresh_token_policy は reuse) */
    public static function stoppedReuseCases(): array
    {
        return [
            'ブロック中' => ['client_blocked'],
            '無効化中' => ['integration_disabled'],
        ];
    }

    #[DataProvider('stoppedReuseCases')]
    public function test_a_stopped_link_with_reuse_keeps_the_refresh_token_and_can_refresh_repeatedly(string $errorCode): void
    {
        $client = $this->createClient(["https://stopped-reuse-{$errorCode}.example/cb"], 'Stopped reuse');
        $tokens = $this->obtainTokens($client, self::SCOPES, "stopped-reuse-{$errorCode}@example.com", "backend-token-stopped-reuse-{$errorCode}");
        $this->fakeStopped($errorCode, 'reuse');

        for ($i = 0; $i < 3; $i++) {
            $refreshed = $this->refresh($tokens['refresh_token'], $client)->assertOk();
            // リフレッシュトークンは固定: 応答の refresh_token は受け取った文字列と同じ。
            $this->assertSame($tokens['refresh_token'], $refreshed->json('refresh_token'));
        }

        // 使用済みにならず、再利用の検知も起きない。失効・拒否の監査も残らない。
        $this->assertSame(0, Passport::refreshToken()->newQuery()->where('revoked_reason', 'reuse_detected')->count());
        $this->assertSame(0, Passport::refreshToken()->newQuery()->where('revoked_reason', 'rotated')->count());
        $this->assertSame(0, McpAuditLog::query()->where('result', McpAuditLog::RESULT_REVOKED)->count());
        $this->assertSame(3, McpAuditLog::query()->where('tool_name', 'oauth/refresh')->where('result', McpAuditLog::RESULT_SUCCESS)->count());
    }

    public static function stoppedRotatingCases(): array
    {
        return [
            'ブロック中・rotate' => ['client_blocked', 'rotate'],
            'ブロック中・項目なし' => ['client_blocked', null],
            '無効化中・rotate' => ['integration_disabled', 'rotate'],
            '無効化中・項目なし' => ['integration_disabled', null],
        ];
    }

    #[DataProvider('stoppedRotatingCases')]
    public function test_a_stopped_link_without_reuse_rotates_the_refresh_token_and_detects_reuse(string $errorCode, ?string $policy): void
    {
        $client = $this->createClient(['https://stopped-rotate-'.md5($errorCode.$policy).'.example/cb'], 'Stopped rotate');
        $tokens = $this->obtainTokens($client, self::SCOPES, 'stopped-rotate-'.md5($errorCode.$policy).'@example.com', 'backend-token-stopped-rotate-'.md5($errorCode.$policy));
        $this->fakeStopped($errorCode, $policy);

        $refreshed = $this->refresh($tokens['refresh_token'], $client)->assertOk();
        $this->assertNotSame($tokens['refresh_token'], $refreshed->json('refresh_token'));

        // 毎回更新済みの旧トークンの再送は再利用として拒否する(従来どおり)。
        $this->refresh($tokens['refresh_token'], $client)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $this->assertSame(0, Passport::refreshToken()->newQuery()->where('revoked', false)->count());
    }
}
