<?php

namespace App\Console\Commands;

use App\Console\Attributes\AdminExecutable;
use App\Console\CurrentAdminCommandRun;
use App\Domain\EventSourcing\CommandBus;
use App\Domain\Integration\Commands\RevokeIntegration;
use App\Domain\Integration\Support\IntegrationRevocationReason;
use App\Models\ApplicationIntegration;
use App\Models\IntegrationClientType;
use Illuminate\Console\Command;

/**
 * MCP連携の全体OFF用: 未削除(有効・無効化中)の`mcp_client`の連携を全て`RevokeIntegration`で停止する(changeset 20261224 決定10)
 * (連携トークンの削除と`application_integration.revoked`の記録。docs/25-usecases-integrations-mcp.md)。
 * 試し実行(`--dry-run`)は対象を出力するだけで、トークンを削除せずイベントも記録しない。
 * 手動の個人API連携(`api_client`等)は対象外。
 */
#[AdminExecutable(
    label: 'MCP連携の一括停止',
    rules: ['dry-run' => ['nullable', 'boolean']],
    ui: ['dry-run' => ['control' => 'checkbox']],
)]
class RevokeAllMcpIntegrationsCommand extends Command
{
    protected $signature = 'integrations:revoke-all-mcp
        {--dry-run : 試し実行(対象を表示するだけで、トークンを削除せずイベントも記録しない)}';

    protected $description = '未削除のMCP連携(mcp_client。有効・無効化中)を全て停止する。AIクライアントからの接続が全員使えなくなる。試し実行は対象の件数を表示するだけ';

    public function handle(CommandBus $commandBus): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $executorId = CurrentAdminCommandRun::get()?->requested_by_user_id;

        $integrations = ApplicationIntegration::query()
            ->where('client_type', IntegrationClientType::MCP_CLIENT)
            ->where('status', '!=', 'revoked')
            ->get();

        foreach ($integrations as $integration) {
            $this->line("{$integration->client_name} ({$integration->id}) を停止します。");

            if (! $dryRun) {
                $commandBus->dispatch(new RevokeIntegration(
                    integrationId: $integration->id,
                    revokedByUserId: $executorId ?? $integration->owner_user_id,
                    reason: IntegrationRevocationReason::REVOKE_ALL,
                ));
            }
        }

        $count = $integrations->count();
        $this->info($dryRun ? "{$count} 件が対象です(試し実行のため未停止)。" : "{$count} 件のMCP連携を停止しました。");

        return self::SUCCESS;
    }
}
