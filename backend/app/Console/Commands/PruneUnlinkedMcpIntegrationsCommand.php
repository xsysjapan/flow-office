<?php

namespace App\Console\Commands;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\Integration\Commands\RevokeIntegration;
use App\Domain\Integration\Support\IntegrationRevocationReason;
use App\Models\McpLinkCode;
use Illuminate\Console\Command;

/**
 * UC-I004: コードの期限が切れても交換されなかった(`used_at`がnullの)MCP連携を、`RevokeIntegration`で
 * 停止し、コード行を削除する(孤児の連携トークンを残さない)。スケジューラーから1分ごとに実行する。
 */
class PruneUnlinkedMcpIntegrationsCommand extends Command
{
    protected $signature = 'integrations:prune-unlinked-mcp';

    protected $description = '期限切れで交換されなかったMCP連携を停止し、ワンタイムコードを削除する';

    public function handle(CommandBus $commandBus): int
    {
        $count = 0;
        $codes = McpLinkCode::query()
            ->whereNull('used_at')->where('expires_at', '<', now())
            ->with('integration')
            ->get();

        foreach ($codes as $code) {
            $integration = $code->integration;
            if ($integration !== null && $integration->status === 'active') {
                $commandBus->dispatch(new RevokeIntegration(
                    integrationId: $integration->id,
                    revokedByUserId: $integration->owner_user_id,
                    reason: IntegrationRevocationReason::UNLINKED,
                ));
                $count++;
            }
            $code->delete();
        }

        $this->info("{$count} 件の未使用のMCP連携を停止しました。");

        return self::SUCCESS;
    }
}
