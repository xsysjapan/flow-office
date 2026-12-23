<?php

namespace App\Console\Commands;

use App\Models\McpAuditLog;
use Illuminate\Console\Command;

/**
 * 監査ログ(mcp_audit_logs)を保持期間を過ぎたものから削除する(スケジュール実行)。
 * 失効の記録(result='revoked')は config mcp.audit_revoked_retention_days(既定365日)、それ以外は
 * mcp.audit_log_retention_days(既定90日)で保持する。
 */
class PruneAuditLogs extends Command
{
    protected $signature = 'mcp:prune-audit-logs';

    protected $description = '保持期間を過ぎたMCP監査ログを削除する(失効の記録は別の保持期間)';

    public function handle(): int
    {
        $days = (int) config('mcp.audit_log_retention_days', 90);
        $revokedDays = (int) config('mcp.audit_revoked_retention_days', 365);

        $deleted = McpAuditLog::query()
            ->where('result', '!=', McpAuditLog::RESULT_REVOKED)
            ->where('created_at', '<', now()->subDays($days))
            ->delete();

        $deletedRevoked = McpAuditLog::query()
            ->where('result', McpAuditLog::RESULT_REVOKED)
            ->where('created_at', '<', now()->subDays($revokedDays))
            ->delete();

        $this->info("{$deleted}件の監査ログを削除しました({$days}日より前)。");
        $this->info("{$deletedRevoked}件の失効の記録を削除しました({$revokedDays}日より前)。");

        return self::SUCCESS;
    }
}
