<?php

namespace App\Console\Commands;

use App\Mcp\Support\IntegrationRevocationNotifier;
use App\Models\PendingIntegrationRevocation;
use Illuminate\Console\Command;

/**
 * backendへ送れなかった連携の失効通知を、再送の期限が来たものから再送する(5分ごとにスケジュール実行)。
 * 送れた行は削除、上限(12回)に達した行は破棄する。持ち主のメールは出力しない。
 */
class RetryRevocationNotices extends Command
{
    protected $signature = 'mcp:retry-revocation-notices';

    protected $description = 'backendへ送れなかった連携の失効通知を再送する(期限が来た分)';

    public function handle(IntegrationRevocationNotifier $notifier): int
    {
        $due = PendingIntegrationRevocation::query()
            ->where('next_attempt_at', '<=', now())
            ->orderBy('id')
            ->limit(100)
            ->get();

        foreach ($due as $pending) {
            $notifier->retry($pending);
        }

        $this->info(count($due).'件の連携失効通知を再送しました。');

        return self::SUCCESS;
    }
}
