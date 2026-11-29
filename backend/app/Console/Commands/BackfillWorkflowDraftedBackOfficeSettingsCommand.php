<?php

namespace App\Console\Commands;

use App\Console\Attributes\AdminExecutable;
use App\Console\CurrentAdminCommandRun;
use App\Domain\EventSourcing\Rebuild\ReadModelRebuilder;
use App\Domain\EventSourcing\Rebuild\WorkflowDraftedBackOfficeSettingsMigrator;
use App\Services\EventSourcing\ReadModelRebuildRunService;
use Illuminate\Console\Command;
use Throwable;

/**
 * 申請種別マスタを持つ申請の起票イベント(Drafted)に、申請時点のバックオフィスの設定を足し、ReadModelを作り直して検証する運用コマンド
 * (docs/changesets/20261129-workflow-link-tables 論点3・4)。
 *
 * - 既定は試し実行(作り直しと検証まで行ってロールバックする。何も変えない)。`--execute`で、バックアップ表を作ったうえで実行する。
 * - 検証が合わなければ全て戻る(バックアップ表は残る)。対象が無ければ何もしない(2回目以降)。
 * - 記録・心拍・メンテナンス・排他は`read-models:rebuild`と同じ仕組みを使う。
 */
#[AdminExecutable(label: '申請時点のバックオフィス設定のイベント化(移行)')]
class BackfillWorkflowDraftedBackOfficeSettingsCommand extends Command
{
    protected $signature = 'events:backfill-workflow-drafted-backoffice-settings
        {--execute : 移行を実行する(省略時は試し実行で、何も変更しない)}';

    protected $description = '申請種別マスタを持つ申請の起票イベントに、移行の時点のバックオフィスの設定を足し、ReadModelを作り直して検証する。'
        .'既定は試し実行(件数と内容を出すだけ)。--execute で実行する。実行中は全利用者がメンテナンス中(全API 503)になる。'
        .'日次バッチの時刻(1:00〜2:20)を避けて実行すること。';

    public function handle(WorkflowDraftedBackOfficeSettingsMigrator $migrator, ReadModelRebuildRunService $runService): int
    {
        $execute = (bool) $this->option('execute');
        $dryRun = ! $execute;
        $startedAt = microtime(true);

        $run = CurrentAdminCommandRun::get();
        $direct = $run === null;
        if ($direct) {
            $run = $runService->startDirectRun($dryRun, ReadModelRebuildRunService::BACKFILL_WORKFLOW_DRAFTED_COMMAND_NAME);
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
        if ($summary['status'] === 'nothing') {
            $this->info('対象なし(申請種別マスタを持つ起票イベントで、申請時点の設定が無いものが無い)。何も変更していません。');

            return;
        }

        $this->info("作り直す起票イベント: {$summary['event_count']} 件(申請種別マスタの値を足す)");
        $mapping = $summary['mapping'];
        $this->table(['stored_events.id', '申請(集約ID)', '申請種別', 'バックオフィスのタスク', '処理区分'], array_map(
            fn (array $row) => [$row['id'], $row['aggregate_uuid'], $row['request_type'], $row['requires_task'] ? 'あり' : 'なし', $row['task_type']],
            array_slice($mapping, 0, 50),
        ));
        if (count($mapping) > 50) {
            $this->line('(対応表は先頭 50 件のみ表示)');
        }

        if ($summary['dry_run']) {
            $this->info('試し実行(データは変更していません。--execute で移行します)');
            $this->line('作り直しと検証は、ロールバックの前に行いました(合格)。バックオフィスの設定の表の行数: '.$summary['backoffice_rows']);

            return;
        }

        $this->info('起票イベントを書き換え、ReadModelを作り直して、検証に合格しました。');
        $this->line('バックアップ表: '.$summary['backup_table']);
        $this->line('バックオフィスの設定の表の行数: '.$summary['backoffice_rows']);
        $this->line('ReadModelの作り直し: 変更のあったテーブル '.$summary['changed_tables'].' 件');
        $this->table(
            ['テーブル', '前', '後', '変更'],
            array_map(fn (array $row) => [$row['table'], $row['before'], $row['after'], $row['changed'] ? '変更あり' : ''], $summary['tables']),
        );
    }
}
