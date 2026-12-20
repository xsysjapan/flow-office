<?php

namespace Tests\Feature\AccessControl;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * GET /api/access/me は連携(MCP等)の限定トークンでも呼べる必要がある。`profile:self:read` は連携登録時に
 * 必ず付与されるスコープで、MCPが実行時の Feature/Permission の確認に使う。
 */
class AccessMeTokenAbilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_profile_self_read_token_can_read_own_access(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('連携', ['profile:self:read'])->plainTextToken;

        $this->withToken($token)->getJson('/api/access/me')
            ->assertOk()
            ->assertJsonStructure(['features', 'permissions', 'global_permissions', 'explanation']);
    }

    public function test_token_without_profile_self_read_is_forbidden(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('連携', ['punch:self'])->plainTextToken;

        $this->withToken($token)->getJson('/api/access/me')->assertForbidden();
    }

    public function test_full_access_login_token_can_read_access(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('login', ['*'])->plainTextToken;

        $this->withToken($token)->getJson('/api/access/me')
            ->assertOk()
            ->assertJsonStructure(['features', 'permissions', 'global_permissions', 'explanation']);
    }

    public function test_token_scopes_lists_the_abilities_of_a_limited_token(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('連携', ['profile:self:read', 'attendance:self:read'])->plainTextToken;

        $this->withToken($token)->getJson('/api/access/me')
            ->assertOk()
            ->assertJsonPath('token_scopes', ['profile:self:read', 'attendance:self:read']);
    }

    public function test_token_scopes_is_the_wildcard_for_a_full_access_login(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('login', ['*'])->plainTextToken;

        $this->withToken($token)->getJson('/api/access/me')->assertOk()->assertJsonPath('token_scopes', ['*']);
    }

    public function test_token_scopes_is_the_wildcard_for_a_session_login(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->getJson('/api/access/me')->assertOk()->assertJsonPath('token_scopes', ['*']);
    }
}
