<?php

namespace Tests\Feature\Integration;

use App\Domain\AccessControl\AccessControlCatalog;
use App\Domain\AccessControl\Services\SyncAccessControlCatalog;
use App\Domain\Integration\Services\ApplicationClientTrustPolicy;
use App\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 新しい権限 oauth_client.trust を、導入前から存在する管理者ロールへ付与する運用コマンド
 * (`access-control:grant-oauth-client-trust-permission`。変更セット 20261220-trusted-mcp-clients 決定9)。
 * 付与は`ChangeRolePermissions`(`role.permissions_changed`)で行い、既存の権限は残す。
 */
class GrantOAuthClientTrustPermissionTest extends TestCase
{
    use RefreshDatabase;

    private Role $adminRole;

    protected function setUp(): void
    {
        parent::setUp();

        // 権限カタログの同期(デプロイで走る access-control:sync-catalog と同じ処理)。
        (new SyncAccessControlCatalog)->sync();

        // 導入前の環境の管理者ロール: oauth_client.trust を持たず、既存の権限(user.manage・attendance.read)だけを持つ。
        // user.manage は管理者ロールから外せない(ChangeRolePermissionsHandlerの規則)ため、本番と同じく含める。
        $this->adminRole = Role::query()->firstOrCreate(['code' => Role::ADMIN], ['name' => 'Admin']);
        $this->adminRole->update(['status' => 'active']);
        DB::table('permission_role')->where('role_id', $this->adminRole->id)->delete();
        foreach (['user.manage', 'attendance.read'] as $code) {
            DB::table('permission_role')->insert([
                'role_id' => $this->adminRole->id,
                'permission_id' => DB::table('permissions')->where('code', $code)->value('id'),
            ]);
        }
    }

    private function permissionCodesOfAdmin(): array
    {
        return DB::table('permission_role')
            ->join('permissions', 'permissions.id', '=', 'permission_role.permission_id')
            ->where('permission_role.role_id', $this->adminRole->id)
            ->orderBy('permissions.code')
            ->pluck('permissions.code')
            ->all();
    }

    private function permissionsChangedCount(): int
    {
        return DB::table('stored_events')->where('event_class', 'role.permissions_changed')->count();
    }

    public function test_the_trial_run_changes_nothing(): void
    {
        $this->artisan('access-control:grant-oauth-client-trust-permission')
            ->expectsOutputToContain('試し実行')
            ->assertSuccessful();

        $this->assertSame(['attendance.read', 'user.manage'], $this->permissionCodesOfAdmin());
        $this->assertSame(0, $this->permissionsChangedCount());
    }

    public function test_execute_grants_the_permission_to_the_existing_admin_role_and_keeps_the_others_as_an_event(): void
    {
        $this->artisan('access-control:grant-oauth-client-trust-permission --execute')
            ->expectsOutputToContain('付与しました')
            ->assertSuccessful();

        $this->assertSame(['attendance.read', ApplicationClientTrustPolicy::PERMISSION, 'user.manage'], $this->permissionCodesOfAdmin());
        // 権限の変更はイベントとして記録される(permission_roleへの直接の書き込みはしない)。
        $this->assertSame(1, $this->permissionsChangedCount());
    }

    public function test_executing_again_changes_nothing(): void
    {
        $this->artisan('access-control:grant-oauth-client-trust-permission --execute')->assertSuccessful();

        $this->artisan('access-control:grant-oauth-client-trust-permission --execute')
            ->expectsOutputToContain('既に付与されています')
            ->assertSuccessful();

        $this->assertSame(1, $this->permissionsChangedCount());
        $this->assertSame(1, DB::table('permission_role')->where('role_id', $this->adminRole->id)
            ->where('permission_id', DB::table('permissions')->where('code', ApplicationClientTrustPolicy::PERMISSION)->value('id'))->count());
    }

    public function test_a_fresh_environment_gets_the_permission_from_the_seeder_so_the_command_is_not_needed(): void
    {
        // 新規環境: AccessControlSeederは管理者ロールへ全カタログ権限を付ける(カタログに追加された権限を含む)。
        $this->assertContains(ApplicationClientTrustPolicy::PERMISSION, array_keys(AccessControlCatalog::PERMISSIONS));
    }
}
