<?php

namespace App\Console\Commands;

use App\Console\Attributes\AdminExecutable;
use App\Console\CurrentAdminCommandRun;
use App\Domain\AccessControl\Commands\ChangeRolePermissions;
use App\Domain\EventSourcing\CommandBus;
use App\Domain\Integration\Services\ApplicationClientTrustPolicy;
use App\Models\Role;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * 新しい権限`oauth_client.trust`(自動信頼ルールとブロックの管理)を、既存の管理者ロール(admin)へ付与する運用コマンド
 * (変更セット docs/changesets/20261220-trusted-mcp-clients 決定9)。
 * 新規環境は`AccessControlSeeder`が全カタログ権限を付けるため、既存環境の付与だけがこのコマンドの対象。
 * 付与は`ChangeRolePermissions`(`role.permissions_changed`を記録)で行い、`permission_role`へ直接書かない。
 * 既定は試し実行(何も変更しない)。`--execute`で実行する。既に付与済みなら何もしない(冪等)。
 */
#[AdminExecutable(label: '自動信頼ルール・ブロック管理権限の管理者ロールへの付与')]
class GrantOAuthClientTrustPermissionCommand extends Command
{
    protected $signature = 'access-control:grant-oauth-client-trust-permission
        {--execute : 管理者ロールに付与する(省略時は試し実行で、何も変更しない)}';

    protected $description = '管理者ロール(admin)へ oauth_client.trust(自動信頼ルールとブロックの管理)を付与する。付与済みなら何もしない。既定は試し実行(--execute で実行)';

    public function handle(CommandBus $commandBus): int
    {
        $role = Role::query()->where('code', Role::ADMIN)->first();
        if ($role === null) {
            $this->error('管理者ロール(admin)が見つかりません。');

            return self::FAILURE;
        }

        $permissionId = DB::table('permissions')->where('code', ApplicationClientTrustPolicy::PERMISSION)->value('id');
        if ($permissionId === null) {
            $this->error('権限 '.ApplicationClientTrustPolicy::PERMISSION.' が未登録です。先に access-control:sync-catalog を実行してください。');

            return self::FAILURE;
        }
        $permissionId = (int) $permissionId;

        $current = DB::table('permission_role')->where('role_id', $role->id)->pluck('permission_id')->map(fn ($id) => (int) $id)->all();
        if (in_array($permissionId, $current, true)) {
            $this->info('管理者ロールには '.ApplicationClientTrustPolicy::PERMISSION.' が既に付与されています(変更なし)。');

            return self::SUCCESS;
        }

        if (! $this->option('execute')) {
            $this->info('試し実行: 管理者ロールに '.ApplicationClientTrustPolicy::PERMISSION.' を付与します(未実行)。--execute で実行します。');

            return self::SUCCESS;
        }

        $commandBus->dispatch(new ChangeRolePermissions(
            roleId: (int) $role->id,
            permissionIds: [...$current, $permissionId],
            actorUserId: CurrentAdminCommandRun::get()?->requested_by_user_id,
        ));

        $this->info('管理者ロールに '.ApplicationClientTrustPolicy::PERMISSION.' を付与しました。');

        return self::SUCCESS;
    }
}
