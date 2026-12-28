<?php

namespace App\Console\Commands;

use App\Console\Attributes\AdminExecutable;
use App\Console\CurrentAdminCommandRun;
use App\Domain\EventSourcing\Rebuild\ReadModelRebuilder;
use App\Domain\Integration\Migration\OAuthClientTrustMigrator;
use App\Services\EventSourcing\ReadModelRebuildRunService;
use Illuminate\Console\Command;
use Throwable;

/**
 * 認定の一本化(OAuth2クライアントの信頼)に伴い、旧イベント(mcp_client.*・mcp_destination.*)を新しいイベント構成へ作り直す運用コマンド
 * (変更セット 20261227-oauth-client-trust 仕様確定事項F)。一回限り。再実行は対象なしで何も変更しない(冪等)。
 *
 * - 既定は試し実行(mcpの一覧をスナップショットに保存し、全てを仮に当てて検証してから戻す。何も変更しない)。`--execute`で、同じスナップショットを使って実行する。
 * - 記録・心拍・メンテナンス・排他は`read-models:rebuild`と同じ仕組みを使う。
 */
#[AdminExecutable(label: 'OAuth2クライアントの信頼への一本化(過去データの作り直し)')]
class MigrateOAuthClientTrustCommand extends Command
{
    protected $signature = 'integrations:migrate-oauth-client-trust
        {--execute : 旧イベントを新しいイベント構成へ作り直す(省略時は試し実行で、何も変更しない。実行の前に試し実行が必要)}';

    protected $description = '旧い認定のイベント(mcp_client.*・mcp_destination.*)を、OAuth2クライアントの信頼・自動信頼ルールのイベントへ作り直し、連携の登録イベントを書き換え、未完了の認定依頼を取り下げ、ReadModelを作り直して検証する。'
        .'既定は試し実行(mcpの一覧を保存して検証するだけ)。--execute で、同じスナップショットを使って実行する。実行中は全利用者がメンテナンス中(全API 503)になる。'
        .'日次バッチの時刻(1:00〜2:20)を避けて実行すること。本番の実行はユーザーの明示的な許可を得てから。';

    public function handle(OAuthClientTrustMigrator $migrator, ReadModelRebuildRunService $runService): int
    {
        $execute = (bool) $this->option('execute');
        $dryRun = ! $execute;
        $startedAt = microtime(true);
        $commandName = ReadModelRebuildRunService::MIGRATE_OAUTH_CLIENT_TRUST_COMMAND_NAME;

        $run = CurrentAdminCommandRun::get();
        $direct = $run === null;
        if ($direct) {
            $run = $runService->startDirectRun($dryRun, $commandName);
            if ($run === null) {
                $this->error($runService->isRunning()
                    ? ReadModelRebuildRunService::REBUILD_ACTIVE_MESSAGE
                    : ReadModelRebuildRunService::ASSESSMENT_ACTIVE_MESSAGE);

                return self::FAILURE;
            }
        } elseif ($runService->isOtherMaintenanceRunning($run)) {
            $this->error(ReadModelRebuildRunService::REBUILD_ACTIVE_MESSAGE);
            $run->update(['error_message' => ReadModelRebuildRunService::REBUILD_ACTIVE_MESSAGE]);

            return self::FAILURE;
        }

        try {
            ReadModelRebuilder::heartbeat();
            $summary = $migrator->migrate($dryRun, $startedAt);
        } catch (Throwable $e) {
            report($e);
            $message = 'OAuth2クライアントの信頼への一本化に失敗しました。全て戻しています: '.$e->getMessage();
            $this->error($message);
            $run->update(['error_message' => mb_substr($message, 0, 2000)]);
            ReadModelRebuilder::clearHeartbeat();
            if ($direct) {
                $runService->markFailed($run, $message);
            }

            return self::FAILURE;
        }

        $run->update(['summary' => $summary]);
        ReadModelRebuilder::clearHeartbeat();
        $failed = $summary['status'] === 'blocked';
        if ($direct) {
            $failed
                ? $runService->markFailed($run, '問題があるため止めました: '.implode(' / ', $summary['problems']))
                : $runService->markSucceeded($run, $summary);
        }

        $this->printResult($summary);

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /** @param  array<string, mixed>  $summary */
    private function printResult(array $summary): void
    {
        if ($summary['counts'] !== []) {
            $this->line('件数(診断。値は出しません):');
            foreach ($summary['counts'] as $key => $count) {
                $this->line(" - {$key}: {$count}");
            }
            $this->line('旧イベント: '.$this->pairs($summary['old_events']));
            $this->line('新しいイベント: '.$this->pairs($summary['new_events']));
            $this->line('mcpの一覧のスナップショット: '.$summary['snapshot_clients'].' 件('.($summary['snapshot_taken_at'] ?? '-').')');
        }

        $count = $summary['snapshot_clients'];
        if ($summary['status'] === 'blocked') {
            // 止めたときは「使いました」とは言わない
        } elseif ($summary['snapshot_source'] === 'live_no_snapshot') {
            $this->line("試し実行がなかったため、実行時のmcpの一覧({$count}件)を使いました。");
        } elseif ($summary['snapshot_source'] === 'live_fingerprint_changed') {
            $this->line('試し実行のあとに関係するイベントが増えたため、実行時のmcpの一覧を取り直しました。');
        }
        foreach ($summary['warnings'] as $warning) {
            $this->warn('警告: '.$warning);
        }

        if ($summary['status'] === 'blocked') {
            $this->error('問題があるため止めました(何も変更していません)。');
            foreach ($summary['problems'] as $problem) {
                $this->line(' - '.$problem);
            }

            return;
        }
        if ($summary['status'] === 'nothing') {
            $this->info('対象なし(移行済み)。何も変更していません。');

            return;
        }
        if ($summary['dry_run']) {
            $this->info('試し実行(データは変更していません。検証は通りました。--execute で実行します)');
            $this->line('ReadModelの作り直しの差分(試し実行): 変更のあったテーブル '.$summary['changed_tables'].' 件');

            return;
        }

        $this->info('旧イベントを新しいイベント構成へ作り直し、ReadModelを作り直して検証しました。');
        $this->line('バックアップ表: '.$summary['backup_table']);
        $this->table(
            ['テーブル', '前', '後', '変更'],
            array_map(fn (array $row) => [$row['table'], $row['before'], $row['after'], $row['changed'] ? '変更あり' : ''], $summary['tables']),
        );
    }

    /** @param  array<string, int>  $counts */
    private function pairs(array $counts): string
    {
        return $counts === [] ? '(なし)' : implode(', ', array_map(fn ($k, $v) => "{$k}={$v}", array_keys($counts), array_values($counts)));
    }
}
