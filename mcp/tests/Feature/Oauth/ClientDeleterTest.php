<?php

namespace Tests\Feature\Oauth;

use App\Mcp\Support\IntegrationRevocationNotifier;
use App\Models\McpClient;
use App\Models\McpUser;
use App\Models\McpUserBackendToken;
use App\OAuth\ClientDeleter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * クライアント削除(ClientDeleter): トークン・認可コード・backend連携トークンの失効/削除、クライアントのハード削除。
 * backendへの通知は行わない(IntegrationRevocationNotifier を呼ばない)。
 */
class ClientDeleterTest extends TestCase
{
    use RefreshDatabase;

    public function test_deleting_a_client_revokes_its_tokens_and_codes_and_removes_the_client(): void
    {
        Http::fake();
        $this->mock(IntegrationRevocationNotifier::class)->shouldNotReceive('notify');

        $target = $this->createClient(['https://target.example/cb'], 'Target');
        $other = $this->createClient(['https://other.example/cb'], 'Other');
        $user = McpUser::query()->create(['email' => 'deleter@example.com', 'display_name' => 'D']);

        $accessId = bin2hex(random_bytes(20));
        Passport::token()->newQuery()->create([
            'id' => $accessId, 'user_id' => $user->getKey(), 'client_id' => $target->getKey(),
            'scopes' => '["mcp:use"]', 'revoked' => false, 'expires_at' => now()->addMinutes(15),
        ]);
        Passport::refreshToken()->newQuery()->create([
            'id' => bin2hex(random_bytes(20)), 'access_token_id' => $accessId, 'revoked' => false, 'expires_at' => now()->addDays(30),
        ]);
        Passport::authCode()->newQuery()->create([
            'id' => bin2hex(random_bytes(40)), 'user_id' => $user->getKey(), 'client_id' => $target->getKey(),
            'scopes' => '["mcp:use"]', 'revoked' => false, 'expires_at' => now()->addMinutes(10),
        ]);

        $otherAccessId = bin2hex(random_bytes(20));
        Passport::token()->newQuery()->create([
            'id' => $otherAccessId, 'user_id' => $user->getKey(), 'client_id' => $other->getKey(),
            'scopes' => '["mcp:use"]', 'revoked' => false, 'expires_at' => now()->addMinutes(15),
        ]);

        $backend = new McpUserBackendToken(['mcp_user_id' => $user->getKey(), 'passport_client_id' => $target->getKey(), 'integration_id' => 'integ-t']);
        $backend->setPlainToken('backend-token-target');
        $backend->save();
        $otherBackend = new McpUserBackendToken(['mcp_user_id' => $user->getKey(), 'passport_client_id' => $other->getKey(), 'integration_id' => 'integ-o']);
        $otherBackend->setPlainToken('backend-token-other');
        $otherBackend->save();

        app(ClientDeleter::class)->delete((string) $target->getKey());

        $this->assertNull(McpClient::query()->find($target->getKey()));
        $this->assertTrue((bool) Passport::token()->newQuery()->whereKey($accessId)->value('revoked'));
        $this->assertTrue((bool) Passport::refreshToken()->newQuery()->where('access_token_id', $accessId)->value('revoked'));
        $this->assertTrue((bool) Passport::authCode()->newQuery()->where('client_id', $target->getKey())->value('revoked'));
        $this->assertSame(0, McpUserBackendToken::query()->where('passport_client_id', $target->getKey())->count());

        // 他のクライアントは触らない
        $this->assertNotNull(McpClient::query()->find($other->getKey()));
        $this->assertFalse((bool) Passport::token()->newQuery()->whereKey($otherAccessId)->value('revoked'));
        $this->assertSame(1, McpUserBackendToken::query()->where('passport_client_id', $other->getKey())->count());

        Http::assertNothingSent();
    }

    public function test_deleting_an_unknown_id_does_nothing(): void
    {
        $client = $this->createClient();

        app(ClientDeleter::class)->delete('00000000-0000-0000-0000-000000000000');
        app(ClientDeleter::class)->delete('not-a-uuid');

        $this->assertNotNull(McpClient::query()->find($client->getKey()));
    }
}
