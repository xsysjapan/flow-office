<?php

namespace App\Console\Commands;

use App\Models\McpClient;
use Illuminate\Console\Command;
use Laravel\Passport\Passport;

/**
 * 90日間トークンが一度も発行されていないDCRクライアント(dynamically_registered)を削除する
 * (スケジュール実行)。事前登録クライアントは対象外。
 */
class PruneClients extends Command
{
    protected $signature = 'mcp:prune-clients';

    protected $description = '90日間トークン未発行のDCR登録クライアントを削除する';

    public function handle(): int
    {
        $days = (int) config('mcp.unused_client_retention_days', 90);

        $deleted = 0;
        McpClient::query()
            ->where('dynamically_registered', true)
            ->where('created_at', '<', now()->subDays($days))
            ->whereNotIn('id', Passport::token()->newQuery()->select('client_id'))
            ->each(function (McpClient $client) use (&$deleted): void {
                $client->delete();
                $deleted++;
            });

        $this->info("{$deleted}件のDCRクライアントを削除しました({$days}日間トークン未発行)。");

        return self::SUCCESS;
    }
}
