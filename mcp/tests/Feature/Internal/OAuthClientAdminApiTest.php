<?php

namespace Tests\Feature\Internal;

use App\Http\Middleware\EnsureAdminSecret;
use App\Models\McpAuditLog;
use App\Models\McpClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Laravel\Passport\ClientRepository;
use Tests\TestCase;

/**
 * 管理内部API(/internal/clients)。認証・無効化・スロットル・CRUD・DCR由来の扱い・client_secretの露出・監査。
 */
class OAuthClientAdminApiTest extends TestCase
{
    use RefreshDatabase;

    private const REDIRECT = 'https://admin-made.example/unique-callback-path-xyz';

    protected function setUp(): void
    {
        parent::setUp();
        // スロットルのカウンタ(array ストア)をテスト間で持ち越さない
        Cache::flush();
    }

    /** @return array<string, string> */
    private function admin(): array
    {
        return [EnsureAdminSecret::HEADER => TestCase::ADMIN_SHARED_SECRET];
    }

    public function test_missing_or_wrong_secret_is_401(): void
    {
        $this->getJson('/internal/clients')->assertStatus(401)->assertJson(['error_code' => 'unauthorized']);
        $this->withHeaders([EnsureAdminSecret::HEADER => 'wrong'])->getJson('/internal/clients')
            ->assertStatus(401)->assertJson(['error_code' => 'unauthorized'])->assertJsonStructure(['message']);
    }

    public function test_unset_secret_disables_all_endpoints_with_404(): void
    {
        config(['mcp.admin_shared_secret' => null]);
        $client = $this->createClient();

        $this->withHeaders($this->admin())->getJson('/internal/clients')->assertStatus(404)->assertJson(['error_code' => 'admin_api_disabled']);
        $this->withHeaders($this->admin())->postJson('/internal/clients', ['name' => 'x', 'redirect_uris' => [self::REDIRECT], 'is_confidential' => false])
            ->assertStatus(404)->assertJson(['error_code' => 'admin_api_disabled']);
        $this->withHeaders($this->admin())->patchJson('/internal/clients/'.$client->getKey(), ['name' => 'x', 'redirect_uris' => [self::REDIRECT]])
            ->assertStatus(404)->assertJson(['error_code' => 'admin_api_disabled']);
        $this->withHeaders($this->admin())->deleteJson('/internal/clients/'.$client->getKey())->assertStatus(404);
        $this->assertNotNull(McpClient::query()->find($client->getKey()));
    }

    public function test_mcp_disabled_returns_503_in_the_common_error_shape(): void
    {
        config(['mcp.enabled' => false]);

        $this->withHeaders($this->admin())->getJson('/internal/clients')
            ->assertStatus(503)
            ->assertJson(['error_code' => 'temporarily_unavailable'])
            ->assertJsonStructure(['message', 'error_code']);
    }

    public function test_requests_are_throttled_per_ip_before_authentication(): void
    {
        for ($i = 0; $i < 30; $i++) {
            $this->withHeaders([EnsureAdminSecret::HEADER => 'wrong'])->getJson('/internal/clients')->assertStatus(401);
        }

        $this->withHeaders([EnsureAdminSecret::HEADER => 'wrong'])->getJson('/internal/clients')->assertStatus(429);
        // 正しいシークレットでも制限の中は通らない(スロットルは認証より前)
        $this->withHeaders($this->admin())->getJson('/internal/clients')->assertStatus(429);
    }

    public function test_index_lists_only_active_authorization_code_clients_sorted_by_name_then_id(): void
    {
        $b = $this->createClient(['https://b.example/cb'], 'Beta');
        $a1 = $this->createClient(['https://a.example/cb'], 'Alpha');
        $a2 = $this->createClient(['https://a2.example/cb'], 'Alpha');
        $dynamic = $this->createClient(['https://dyn.example/cb'], 'Dynamic one', dynamic: true);
        $revoked = $this->createClient(['https://r.example/cb'], 'Revoked');
        $revoked->forceFill(['revoked' => true])->save();
        app(ClientRepository::class)->createPersonalAccessGrantClient('Personal');

        $response = $this->withHeaders($this->admin())->getJson('/internal/clients')->assertOk();

        $ids = array_column($response->json('data'), 'client_id');
        $expected = [$a1, $a2];
        usort($expected, fn ($x, $y) => strcmp((string) $x->getKey(), (string) $y->getKey()));
        $this->assertSame(['Alpha', 'Alpha', 'Beta', 'Dynamic one'], array_column($response->json('data'), 'name'));
        $this->assertSame((string) $expected[0]->getKey(), $ids[0]);
        $this->assertSame((string) $expected[1]->getKey(), $ids[1]);
        $this->assertContains((string) $dynamic->getKey(), $ids);
        $this->assertNotContains((string) $revoked->getKey(), $ids);
        $this->assertCount(4, $ids);

        $item = $response->json('data.0');
        $this->assertSame(['client_id', 'name', 'redirect_uris', 'is_confidential', 'token_endpoint_auth_method', 'registration_type', 'created_at'], array_keys($item));
        $this->assertFalse($item['is_confidential']);
        $this->assertSame('pre_registered', $item['registration_type']);
        $this->assertArrayNotHasKey('client_secret', $item);
        $this->assertSame('dynamic', $response->json('data.3.registration_type'));
    }

    public function test_post_public_client_returns_201_with_null_secret(): void
    {
        $response = $this->withHeaders($this->admin())->postJson('/internal/clients', [
            'name' => 'Muse', 'redirect_uris' => [self::REDIRECT], 'is_confidential' => false,
        ]);

        $response->assertStatus(201);
        $this->assertNull($response->json('client_secret'));
        $this->assertFalse($response->json('is_confidential'));
        $this->assertSame('pre_registered', $response->json('registration_type'));
        $this->assertSame([self::REDIRECT], $response->json('redirect_uris'));
        $this->assertTrue(McpClient::query()->whereKey($response->json('client_id'))->exists());
        $this->assertTrue(McpClient::query()->findOrFail($response->json('client_id'))->verified());
    }

    public function test_post_confidential_client_returns_the_secret_once_and_stores_only_a_hash(): void
    {
        $response = $this->withHeaders($this->admin())->postJson('/internal/clients', [
            'name' => 'Server app', 'redirect_uris' => [self::REDIRECT], 'is_confidential' => true,
        ]);

        $response->assertStatus(201);
        $secret = $response->json('client_secret');
        $this->assertIsString($secret);
        $this->assertNotSame('', $secret);
        $this->assertTrue($response->json('is_confidential'));

        $row = McpClient::query()->findOrFail($response->json('client_id'));
        $this->assertNotSame($secret, $row->getRawOriginal('secret'));
        $this->assertTrue(Hash::check($secret, $row->getRawOriginal('secret')));

        // 以後の一覧・更新の応答には client_secret が出ない
        $list = $this->withHeaders($this->admin())->getJson('/internal/clients')->json('data');
        $this->assertArrayNotHasKey('client_secret', $list[0]);
        $this->assertTrue($this->withHeaders($this->admin())->getJson('/internal/clients')->json('data.0.is_confidential'));
        $patched = $this->withHeaders($this->admin())->patchJson('/internal/clients/'.$row->getKey(), ['name' => 'Renamed', 'redirect_uris' => [self::REDIRECT]]);
        $patched->assertOk();
        $this->assertArrayNotHasKey('client_secret', $patched->json());
        $this->assertStringNotContainsString($secret, $patched->getContent());
    }

    public function test_post_validation_errors_are_422_with_errors_keyed_by_field(): void
    {
        $invalid = $this->withHeaders($this->admin())->postJson('/internal/clients', [
            'name' => 'x', 'redirect_uris' => ['http://agent.example/cb'], 'is_confidential' => false,
        ]);
        $invalid->assertStatus(422)->assertJson(['error_code' => 'validation_failed']);
        $this->assertArrayHasKey('redirect_uris.0', $invalid->json('errors'));

        $this->withHeaders($this->admin())->postJson('/internal/clients', [
            'name' => 'x', 'redirect_uris' => [self::REDIRECT],
        ])->assertStatus(422)->assertJsonPath('error_code', 'validation_failed')->assertJsonStructure(['errors' => ['is_confidential']]);

        $this->assertSame(0, McpClient::query()->count());
    }

    public function test_patch_updates_name_and_redirect_uris_but_not_the_kind(): void
    {
        $client = $this->createClient(['https://old.example/cb'], 'Old');

        $response = $this->withHeaders($this->admin())->patchJson('/internal/clients/'.$client->getKey(), [
            'name' => 'New', 'redirect_uris' => [self::REDIRECT], 'is_confidential' => true,
        ]);

        $response->assertOk()->assertJson(['name' => 'New', 'redirect_uris' => [self::REDIRECT], 'is_confidential' => false]);
        $this->assertArrayNotHasKey('client_secret', $response->json());
        $this->assertFalse(McpClient::query()->findOrFail($client->getKey())->confidential());
    }

    public function test_patch_missing_client_is_404_and_invalid_body_is_422(): void
    {
        $this->withHeaders($this->admin())->patchJson('/internal/clients/00000000-0000-0000-0000-000000000000', ['name' => 'x', 'redirect_uris' => [self::REDIRECT]])
            ->assertStatus(404)->assertJson(['error_code' => 'client_not_found']);

        $client = $this->createClient();
        $this->withHeaders($this->admin())->patchJson('/internal/clients/'.$client->getKey(), ['name' => 'x', 'redirect_uris' => ['https://*.x/cb']])
            ->assertStatus(422)->assertJson(['error_code' => 'validation_failed']);
    }

    public function test_dynamically_registered_client_cannot_be_patched_but_can_be_deleted(): void
    {
        $dynamic = $this->createClient(['https://dyn.example/cb'], 'Dyn', dynamic: true);

        $this->withHeaders($this->admin())->patchJson('/internal/clients/'.$dynamic->getKey(), ['name' => 'x', 'redirect_uris' => [self::REDIRECT]])
            ->assertStatus(422)->assertJson(['error_code' => 'client_not_editable']);
        $this->assertSame('Dyn', McpClient::query()->findOrFail($dynamic->getKey())->name);

        $this->withHeaders($this->admin())->deleteJson('/internal/clients/'.$dynamic->getKey())->assertNoContent();
        $this->assertNull(McpClient::query()->find($dynamic->getKey()));
    }

    public function test_delete_is_idempotent_and_returns_204_for_unknown_ids(): void
    {
        $client = $this->createClient();

        $this->withHeaders($this->admin())->deleteJson('/internal/clients/'.$client->getKey())->assertNoContent();
        $this->withHeaders($this->admin())->deleteJson('/internal/clients/'.$client->getKey())->assertNoContent();
        $this->withHeaders($this->admin())->deleteJson('/internal/clients/00000000-0000-0000-0000-000000000000')->assertNoContent();
        $this->assertNull(McpClient::query()->find($client->getKey()));
    }

    public function test_successful_operations_are_audited_without_secrets_bodies_or_uris(): void
    {
        $created = $this->withHeaders($this->admin())->postJson('/internal/clients', [
            'name' => 'Audited Name', 'redirect_uris' => [self::REDIRECT], 'is_confidential' => true,
        ])->assertStatus(201);
        $secret = (string) $created->json('client_secret');
        $id = (string) $created->json('client_id');

        $this->withHeaders($this->admin())->patchJson('/internal/clients/'.$id, ['name' => 'Audited Renamed', 'redirect_uris' => [self::REDIRECT]])->assertOk();
        $this->withHeaders($this->admin())->deleteJson('/internal/clients/'.$id)->assertNoContent();
        // 失敗・存在しないidは監査に残らない
        $this->withHeaders($this->admin())->patchJson('/internal/clients/'.$id, ['name' => 'x', 'redirect_uris' => [self::REDIRECT]])->assertStatus(404);

        $rows = McpAuditLog::query()->orderBy('id')->get();
        $this->assertSame(['oauth/client_registered', 'oauth/client_updated', 'oauth/client_deleted'], $rows->pluck('tool_name')->all());
        $this->assertSame([$id, $id, $id], $rows->pluck('client_id')->all());
        $this->assertSame('Audited Name', $rows[0]->detail);
        $this->assertSame('success', $rows[0]->result);

        $dump = json_encode($rows->toArray());
        $this->assertStringNotContainsString($secret, $dump);
        $this->assertStringNotContainsString(TestCase::ADMIN_SHARED_SECRET, $dump);
        $this->assertStringNotContainsString(self::REDIRECT, $dump);
    }
}
