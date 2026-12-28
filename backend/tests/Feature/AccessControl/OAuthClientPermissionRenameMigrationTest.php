<?php

namespace Tests\Feature\AccessControl;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 権限キー改名のマイグレーション。権限のIDと、ロールへの付与(permission_role)を保ったままキーだけが変わる。
 */
class OAuthClientPermissionRenameMigrationTest extends TestCase
{
    use RefreshDatabase;

    private function migration(): object
    {
        return require database_path('migrations/2026_12_28_000060_rename_mcp_client_permissions_to_oauth_client.php');
    }

    private function seedOld(): array
    {
        DB::table('roles')->insertOrIgnore(['code' => 'rename_test', 'name' => 'x', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('permission_role')->whereIn('permission_id', DB::table('permissions')->whereIn('code', ['oauth_client.manage', 'oauth_client.trust'])->pluck('id'))->delete();
        DB::table('permissions')->whereIn('code', ['oauth_client.manage', 'oauth_client.trust'])->delete();
        $now = now();
        $ids = [];
        foreach (['manage', 'trust'] as $action) {
            $ids[$action] = DB::table('permissions')->insertGetId(['code' => "mcp_client.$action", 'resource' => 'mcp_client', 'action' => $action, 'description' => 'x', 'created_at' => $now, 'updated_at' => $now]);
        }
        $roleId = DB::table('roles')->value('id');
        foreach ($ids as $id) {
            DB::table('permission_role')->insert(['permission_id' => $id, 'role_id' => $roleId]);
        }

        return [$ids, $roleId];
    }

    public function test_rename_keeps_ids_and_role_grants_and_is_idempotent(): void
    {
        [$ids, $roleId] = $this->seedOld();

        $this->migration()->up();
        $this->migration()->up();

        $this->assertSame(0, DB::table('permissions')->where('code', 'like', 'mcp_client.%')->count());
        foreach ($ids as $action => $id) {
            $row = DB::table('permissions')->where('id', $id)->first();
            $this->assertSame("oauth_client.$action", $row->code);
            $this->assertSame('oauth_client', $row->resource);
            $this->assertSame($action, $row->action);
            $this->assertTrue(DB::table('permission_role')->where(['permission_id' => $id, 'role_id' => $roleId])->exists());
        }
    }

    public function test_when_new_rows_already_exist_grants_are_moved_to_them(): void
    {
        [$ids, $roleId] = $this->seedOld();
        $now = now();
        $newId = DB::table('permissions')->insertGetId(['code' => 'oauth_client.trust', 'resource' => 'oauth_client', 'action' => 'trust', 'description' => 'x', 'created_at' => $now, 'updated_at' => $now]);

        $this->migration()->up();

        $this->assertSame(0, DB::table('permissions')->where('code', 'mcp_client.trust')->count());
        $this->assertTrue(DB::table('permission_role')->where(['permission_id' => $newId, 'role_id' => $roleId])->exists());
        $this->assertSame(1, DB::table('permission_role')->where('permission_id', $newId)->count());
    }
}
