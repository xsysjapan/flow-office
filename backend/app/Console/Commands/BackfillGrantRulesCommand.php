<?php

namespace App\Console\Commands;

use App\Console\Attributes\AdminExecutable;
use App\Console\CurrentAdminCommandRun;
use App\Domain\EventSourcing\Rebuild\GrantRuleBackfillMigrator;
use App\Domain\EventSourcing\Rebuild\ReadModelRebuilder;
use App\Services\EventSourcing\ReadModelRebuildRunService;
use Illuminate\Console\Command;
use Throwable;

/**
 * 旧形式の付与ルール・付与表(親のイベントが無い行)に、作成・版の公開のイベントを作り、ReadModelを作り直して検証する運用コマンド
 * (docs/changesets/20261128-grant-rules-events 論点3b)。
 *
 * - 既定は試し実行(対応表と差分を出すだけ。最後にロールバックする)。`--execute`で、バックアップ表を作ったうえで実行する。
 * - 検証が合わなければ全て戻る(バックアップ表は残る)。対象が無ければ何もしない(2回目以降)。
 * - 記録・心拍・メンテナンス・排他は`read-models:rebuild`と同じ仕組みを使う。
 */
#[AdminExecutable(label: '付与ルール・付与表のイベント化(移行)')]
class BackfillGrantRulesCommand extends Command
{
    protected $signature = 'events:backfill-grant-rules
        {--execute : 移行を実行する(省略時は試し実行で、何も変更しない)}';

    protected $description = '旧形式の有給・特別休暇の付与ルールと有給の法定の付与表の行に、作成・版の公開のイベントを作り、ReadModelを作り直して検証する。'
        .'既定は試し実行(対応表と差分を出すだけ)。--execute で実行する。実行中は全利用者がメンテナンス中(全API 503)になる。'
        .'日次バッチの時刻(1:00〜2:20)を避けて実行すること。';

    public function handle(GrantRuleBackfillMigrator $migrator, ReadModelRebuildRunService $runService): int
    {
        $execute = (bool) $this->option('execute');
        $dryRun = ! $execute;
        $startedAt = microtime(true);

        $run = CurrentAdminCommandRun::get();
        $direct = $run === null;
        if ($direct) {
            $run = $runService->startDirectRun($dryRun, ReadModelRebuildRunService::BACKFILL_GRANT_RULES_COMMAND_NAME);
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
            $wait = (int) config('read_model_rebuild.claim_wait_seconds', 60);
            // 実行中の書き込み(他のリクエスト)が済むのを待つのは、書き込む本実行だけ。
            if ($execute && $wait > 0) {
                sleep($wait);
            }

            $summary = $migrator->migrate($dryRun, $startedAt);
        } catch (Throwable $e) {
            report($e);
            $backup = $migrator->backupTable();
            $message = '移行を実行できませんでした: '.$e->getMessage()
                .($backup !== null ? ' ロールバックしたため、stored_events・ReadModelは変わっていません(バックアップ表 '.$backup.' は残っています)。' : ' 何も変更していません。');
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
        if ($direct) {
            $runService->markSucceeded($run, $summary);
        }

        $this->printResult($summary);

        return self::SUCCESS;
    }

    /** @param  array<string, mixed>  $summary */
    private function printResult(array $summary): void
    {
        $counts = $summary['counts'];
        $this->line("対象: 有給の付与ルール {$counts['paid_rules']} 件・特別休暇の付与ルール {$counts['special_rules']} 件・有給の法定の付与表(通常) {$counts['policy_versions']} 版・(比例) {$counts['proportional_policy_versions']} 版");

        if ($summary['status'] === 'nothing') {
            $this->info('対象なし(親のイベントが無い行が無い)。何も変更していません。');

            return;
        }

        $this->info("作るイベント: {$summary['event_count']} 件(旧ID → 新しいID の対応)");
        $mapping = $summary['mapping'];
        $this->table(['種別', '旧ID・版', '新しいID(集約ID)', '内容'], array_map(
            fn (array $row) => [$row['kind'], $row['old'], $row['new'], $row['name']],
            array_slice($mapping, 0, 50),
        ));
        if (count($mapping) > 50) {
            $this->line('(対応表は先頭 50 件のみ表示)');
        }

        if ($summary['dry_run']) {
            $this->info('試し実行(データは変更していません。--execute で移行します)');
            $this->line('作り直しの結果と移行の前の内容は、ロールバックの前に検証しました(合格)。');

            return;
        }

        $this->info('イベントを書き、ReadModelを作り直して、移行の前の内容と一致することを確かめました。');
        $this->line('バックアップ表: '.$summary['backup_table']);
        $this->line('ReadModelの作り直し: 変更のあったテーブル '.$summary['changed_tables'].' 件');
        $this->table(
            ['テーブル', '前', '後', '変更'],
            array_map(fn (array $row) => [$row['table'], $row['before'], $row['after'], $row['changed'] ? '変更あり' : ''], $summary['tables']),
        );
    }
}
