<?php

namespace App\Console\Commands;

use App\Models\McpAuditLog;
use Illuminate\Console\Command;

/**
 * 監査ログ(mcp_audit_logs)を保持期間(既定90日)を過ぎたものから削除する(スケジュール実行)。
 */
class PruneAuditLogs extends Command
{
    protected $signature = 'mcp:prune-audit-logs';

    protected $description = '保持期間(90日)を過ぎたMCP監査ログを削除する';

    public function handle(): int
    {
        $days = (int) config('mcp.audit_log_retention_days', 90);
        $deleted = McpAuditLog::query()->where('created_at', '<', now()->subDays($days))->delete();

        $this->info("{$deleted}件の監査ログを削除しました({$days}日より前)。");

        return self::SUCCESS;
    }
}
