<?php

namespace Tests\Feature\Integration;

use App\Domain\AccessControl\AccessControlCatalog;
use App\Domain\AccessControl\Services\SyncAccessControlCatalog;
use App\Domain\Integration\Services\McpClientManagePolicy;
use App\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 運用コマンド`access-control:grant-admin-permissions`(docs/changesets/20261224-admin-oauth-client-management 決定8)。
 * 既存の管理者ロールへ`integration.manage`・`mcp_client.manage`を付与する。試し実行は何も変えない。冪等。
 */
class GrantAdminOAuthPermissionsTest extends TestCase
{
    use RefreshDatabase;

    private Role $adminRole;

    protected function setUp(): void
    {
        parent::setUp();

        (new SyncAccessControlCatalog)->sync();

        // 導入前の環境の管理者ロール: 2つの権限を持たず、既存の権限(user.manage・attendance.read)だけを持つ。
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

    /** @return array<int, string> */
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
        $this->artisan('access-control:grant-admin-permissions')
            ->expectsOutputToContain('試し実行')
            ->assertSuccessful();

        $this->assertSame(['attendance.read', 'user.manage'], $this->permissionCodesOfAdmin());
        $this->assertSame(0, $this->permissionsChangedCount());
    }

    public function test_execute_grants_both_permissions_to_the_admin_role_and_keeps_the_others(): void
    {
        $this->artisan('access-control:grant-admin-permissions --execute')
            ->expectsOutputToContain('付与しました')
            ->assertSuccessful();

        $this->assertSame(
            ['attendance.read', 'integration.manage', McpClientManagePolicy::PERMISSION, 'user.manage'],
            $this->permissionCodesOfAdmin(),
        );
        // 権限の変更はイベントとして記録される(permission_roleへの直接の書き込みはしない)。
        $this->assertSame(1, $this->permissionsChangedCount());
    }

    public function test_executing_again_changes_nothing(): void
    {
        $this->artisan('access-control:grant-admin-permissions --execute')->assertSuccessful();

        $this->artisan('access-control:grant-admin-permissions --execute')
            ->expectsOutputToContain('既に付与されています')
            ->assertSuccessful();

        $this->assertSame(1, $this->permissionsChangedCount());
    }

    public function test_only_the_missing_permission_is_granted_when_one_is_already_there(): void
    {
        DB::table('permission_role')->insert([
            'role_id' => $this->adminRole->id,
            'permission_id' => DB::table('permissions')->where('code', 'integration.manage')->value('id'),
        ]);

        $this->artisan('access-control:grant-admin-permissions --execute')->assertSuccessful();

        $this->assertContains(McpClientManagePolicy::PERMISSION, $this->permissionCodesOfAdmin());
        $this->assertSame(1, DB::table('permission_role')->where('role_id', $this->adminRole->id)
            ->where('permission_id', DB::table('permissions')->where('code', 'integration.manage')->value('id'))->count());
        $this->assertSame(1, $this->permissionsChangedCount());
    }

    public function test_the_catalog_and_the_admin_role_of_a_new_environment_have_the_permission(): void
    {
        $this->assertArrayHasKey(McpClientManagePolicy::PERMISSION, AccessControlCatalog::PERMISSIONS);
        $this->assertSame('OAuthアプリ管理', AccessControlCatalog::PERMISSIONS[McpClientManagePolicy::PERMISSION]['name']);
        $this->assertSame(['global'], AccessControlCatalog::PERMISSIONS[McpClientManagePolicy::PERMISSION]['scopes']);
    }
}
