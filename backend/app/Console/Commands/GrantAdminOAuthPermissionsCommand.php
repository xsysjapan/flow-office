<?php

namespace App\Console\Commands;

use App\Console\Attributes\AdminExecutable;
use App\Console\CurrentAdminCommandRun;
use App\Domain\AccessControl\Commands\ChangeRolePermissions;
use App\Domain\EventSourcing\CommandBus;
use App\Domain\Integration\Services\McpClientManagePolicy;
use App\Models\Role;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * 管理者ロール(admin)へ`integration.manage`(連携の一覧・削除)と`mcp_client.manage`(OAuthアプリの登録・変更・削除)を付与する
 * 運用コマンド(docs/changesets/20261224-admin-oauth-client-management 決定8・既存環境用)。
 * 新規環境は`AccessControlSeeder`が全カタログ権限を付けるため、既存環境の付与だけがこのコマンドの対象。
 * 付与は`ChangeRolePermissions`(`role.permissions_changed`を記録)で行い、`permission_role`へ直接書かない。
 * 既定は試し実行(何も変更しない)。`--execute`で実行する。付与済みの権限は何もしない(冪等)。
 */
#[AdminExecutable(label: '管理者ロールへの連携管理・OAuthアプリ管理の権限付与')]
class GrantAdminOAuthPermissionsCommand extends Command
{
    /** 付与する権限(この順で表示する)。 */
    private const PERMISSIONS = ['integration.manage', McpClientManagePolicy::PERMISSION];

    protected $signature = 'access-control:grant-admin-permissions
        {--execute : 管理者ロールに付与する(省略時は試し実行で、何も変更しない)}';

    protected $description = '管理者ロール(admin)へ integration.manage(連携管理)と mcp_client.manage(OAuthアプリ管理)を付与する。付与済みなら何もしない。既定は試し実行(--execute で実行)';

    public function handle(CommandBus $commandBus): int
    {
        $role = Role::query()->where('code', Role::ADMIN)->first();
        if ($role === null) {
            $this->error('管理者ロール(admin)が見つかりません。');

            return self::FAILURE;
        }

        $permissionIds = DB::table('permissions')->whereIn('code', self::PERMISSIONS)->pluck('id', 'code');
        foreach (self::PERMISSIONS as $code) {
            if (! $permissionIds->has($code)) {
                $this->error("権限 {$code} が未登録です。先に access-control:sync-catalog を実行してください。");

                return self::FAILURE;
            }
        }

        $current = DB::table('permission_role')->where('role_id', $role->id)->pluck('permission_id')->map(fn ($id) => (int) $id)->all();
        $missing = [];
        foreach (self::PERMISSIONS as $code) {
            if (! in_array((int) $permissionIds[$code], $current, true)) {
                $missing[] = $code;
            }
        }

        if ($missing === []) {
            $this->info('管理者ロールには '.implode(', ', self::PERMISSIONS).' が既に付与されています(変更なし)。');

            return self::SUCCESS;
        }

        if (! $this->option('execute')) {
            $this->info('試し実行: 管理者ロールに '.implode(', ', $missing).' を付与します(未実行)。--execute で実行します。');

            return self::SUCCESS;
        }

        $commandBus->dispatch(new ChangeRolePermissions(
            roleId: (int) $role->id,
            permissionIds: [...$current, ...array_map(fn (string $code) => (int) $permissionIds[$code], $missing)],
            actorUserId: CurrentAdminCommandRun::get()?->requested_by_user_id,
        ));

        $this->info('管理者ロールに '.implode(', ', $missing).' を付与しました。');

        return self::SUCCESS;
    }
}
