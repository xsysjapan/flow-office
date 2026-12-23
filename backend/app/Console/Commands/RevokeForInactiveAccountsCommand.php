<?php

namespace App\Console\Commands;

use App\Console\Attributes\AdminExecutable;
use App\Console\CurrentAdminCommandRun;
use App\Domain\EventSourcing\CommandBus;
use App\Domain\Integration\Commands\RevokeIntegration;
use App\Domain\Integration\Support\IntegrationRevocationReason;
use App\Models\ApplicationIntegration;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * データ補正用(changesets/20261223-integration-revocation-sync 決定3): 退職・無効化された利用者が、停止されずに残している
 * 未削除(有効・無効化中)の連携を`RevokeIntegration`(reason=account_inactive)で停止する。Reactor(`RevokeIntegrationsOnAccountDeactivatedReactor`)の
 * 導入より前に退職・無効化された利用者が対象。
 *
 * 既定は試し実行(何も記録しない。対象の件数と連携を出す)。--execute で実行する。冪等(停止済みの連携は対象にならない)。
 * `users`はUser文脈のテーブルだが、対象の抽出だけに読む(`AllocateUnallocatedCompensatoryLeaveUsagesCommand`と同じ補正の先例)。
 */
#[AdminExecutable(
    label: '退職・無効化された利用者の連携の停止',
    rules: [
        'execute' => ['nullable', 'boolean'],
    ],
    ui: [
        'execute' => ['control' => 'checkbox'],
    ],
)]
class RevokeForInactiveAccountsCommand extends Command
{
    protected $signature = 'integrations:revoke-for-inactive-accounts
        {--execute : 停止を実行する(省略時は試し実行で、何も変更しない)}';

    protected $description = '退職・無効化された利用者の有効な連携を停止する(既定は試し実行。--execute で実行。冪等)';

    public function handle(CommandBus $commandBus): int
    {
        $execute = (bool) $this->option('execute');
        $executorId = CurrentAdminCommandRun::get()?->requested_by_user_id;

        $inactiveUserIds = User::query()
            ->where(fn ($query) => $query->whereNotIn('account_status', ['active', 'leave'])->orWhereNull('account_status'))
            ->pluck('id');

        $integrations = ApplicationIntegration::query()
            ->whereIn('owner_user_id', $inactiveUserIds)
            ->where('status', '!=', 'revoked')
            ->orderBy('id')
            ->get();

        foreach ($integrations as $integration) {
            $this->line("{$integration->client_name} ({$integration->id}) の所有者 {$integration->owner_user_id} を停止します。");

            if ($execute) {
                $commandBus->dispatch(new RevokeIntegration(
                    integrationId: $integration->id,
                    revokedByUserId: $executorId ?? $integration->owner_user_id,
                    reason: IntegrationRevocationReason::ACCOUNT_INACTIVE,
                ));
            }
        }

        $count = $integrations->count();
        $this->info($execute ? "{$count} 件の連携を停止しました。" : "{$count} 件が対象です(試し実行のため未停止)。");

        return self::SUCCESS;
    }
}
