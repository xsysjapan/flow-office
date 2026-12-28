<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * 権限キーの改名(変更セット 20261227-oauth-client-trust 追補): `mcp_client.manage`→`oauth_client.manage`、`mcp_client.trust`→`oauth_client.trust`。
 * ロールへの付与のイベント(`role.permissions_changed`)・`permission_role`は権限のID(整数)で持つため、キーの文字列を持つのは
 * カタログの`permissions`表(`resource`・`action`・`code`)だけ。IDを保ったまま行を書き換えるので、付与のイベントは作り直さない。
 * デプロイの`access-control:sync-catalog`(migrateの後)は新キーの行が既にあれば更新だけをする。冪等。
 */
return new class extends Migration
{
    private const RENAMES = [
        'mcp_client.manage' => 'oauth_client.manage',
        'mcp_client.trust' => 'oauth_client.trust',
    ];

    public function up(): void
    {
        foreach (self::RENAMES as $old => $new) {
            $oldId = DB::table('permissions')->where('code', $old)->value('id');
            if ($oldId === null) {
                continue;
            }
            [$resource, $action] = explode('.', $new, 2);
            if (DB::table('permissions')->where('code', $new)->doesntExist()) {
                DB::table('permissions')->where('id', $oldId)->update(['code' => $new, 'resource' => $resource, 'action' => $action]);

                continue;
            }
            // 新キーの行が先にできていた(sync-catalogが先に走った)場合は、旧キーの付与を新キーの行へ移して旧行を消す。
            $newId = DB::table('permissions')->where('code', $new)->value('id');
            $roleIds = DB::table('permission_role')->where('permission_id', $oldId)->pluck('role_id');
            foreach ($roleIds as $roleId) {
                DB::table('permission_role')->updateOrInsert(['permission_id' => $newId, 'role_id' => $roleId], []);
            }
            DB::table('permission_role')->where('permission_id', $oldId)->delete();
            DB::table('permission_scope_types')->where('permission_id', $oldId)->delete();
            DB::table('permissions')->where('id', $oldId)->delete();
        }
    }

    public function down(): void
    {
        foreach (self::RENAMES as $old => $new) {
            [$resource, $action] = explode('.', $old, 2);
            DB::table('permissions')->where('code', $new)->update(['code' => $old, 'resource' => $resource, 'action' => $action]);
        }
    }
};
