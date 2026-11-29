<?php

namespace App\Console\Commands;

use App\Console\Attributes\AdminExecutable;
use App\Console\CurrentAdminCommandRun;
use App\Domain\EventSourcing\Rebuild\ReadModelRebuilder;
use App\Domain\EventSourcing\Rebuild\SpecialLeaveTypeBackfillMigrator;
use App\Services\EventSourcing\ReadModelRebuildRunService;
use Illuminate\Console\Command;
use Throwable;

/**
 * 旧形式の特別休暇の種別(イベントの無い行・数字の種別ID)を、イベントから作る状態へ移す運用コマンド
 * (変更セット 20261129-special-leave-type-events 論点3)。付与ルール・Drafted の移行とは、どちらが先でもよい。
 *
 * - 既定は試し実行(対応表と差分を出すだけ。最後にロールバックする)。`--execute`で、バックアップ表を作ったうえで実行する。
 * - 検証が合わなければ全て戻る(バックアップ表は残る)。対象が無ければ何もしない(2回目以降)。
 * - 記録・心拍・メンテナンス・排他は`read-models:rebuild`と同じ仕組みを使う。
 */
#[AdminExecutable(label: '特別休暇の種別のイベント化(移行)')]
class BackfillSpecialLeaveTypesCommand extends Command
{
    protected $signature = 'events:backfill-special-leave-types
        {--execute : 移行を実行する(省略時は試し実行で、何も変更しない)}';

    protected $description = '旧形式の特別休暇の種別(イベントの無い行・数字の種別ID)に、作成のイベントを作り、種別IDの参照を読み替え、ReadModelを作り直して検証する。'
        .'既定は試し実行(対応表と差分を出すだけ)。--execute で実行する。実行中は全利用者がメンテナンス中(全API 503)になる。'
        .'日次バッチの時刻(1:00〜2:20)を避けて実行すること。';

    public function handle(SpecialLeaveTypeBackfillMigrator $migrator, ReadModelRebuildRunService $runService): int
    {
        $execute = (bool) $this->option('execute');
        $dryRun = ! $execute;
        $startedAt = microtime(true);

        $run = CurrentAdminCommandRun::get();
        $direct = $run === null;
        if ($direct) {
            $run = $runService->startDirectRun($dryRun, ReadModelRebuildRunService::BACKFILL_SPECIAL_LEAVE_TYPES_COMMAND_NAME);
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
        $this->line("対象: 旧い種別 {$counts['types']} 件・種別IDの数字の参照 {$counts['references']} 件");

        if ($summary['status'] === 'nothing') {
            $this->info('対象なし(旧い種別の行も数字の種別IDの参照も無い)。何も変更していません。');

            return;
        }

        $this->info("作るイベント: {$summary['event_count']} 件(旧ID → 新しいID の対応)");
        $mapping = $summary['mapping'];
        $this->table(['種別', '旧ID', '新しいID(集約ID)', '名前'], array_map(
            fn (array $row) => [$row['kind'], $row['old'], $row['new'], $row['name']],
            array_slice($mapping, 0, 50),
        ));
        if (count($mapping) > 50) {
            $this->line('(対応表は先頭 50 件のみ表示)');
        }
        if ($summary['preserved_tables'] !== []) {
            $this->line('保持する表(他の保留中の移行が処理する。作り直さない): '.implode(', ', $summary['preserved_tables']));
        }

        if ($summary['dry_run']) {
            $this->info('試し実行(データは変更していません。--execute で移行します)');
            $this->line('作り直しの結果と移行の前の内容は、ロールバックの前に検証しました(合格)。');

            return;
        }

        $this->info('イベントを書き、種別IDを読み替え、ReadModelを作り直して、移行の前の内容と一致することを確かめました。');
        $this->line('バックアップ表: '.$summary['backup_table']);
        $this->line('ReadModelの作り直し: 変更のあったテーブル '.$summary['changed_tables'].' 件');
        $this->table(
            ['テーブル', '前', '後', '変更'],
            array_map(fn (array $row) => [$row['table'], $row['before'], $row['after'], $row['changed'] ? '変更あり' : ''], $summary['tables']),
        );
    }
}
