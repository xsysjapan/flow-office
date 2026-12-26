<?php

namespace App\Console\Commands;

use App\Console\Attributes\AdminExecutable;
use App\Console\CurrentAdminCommandRun;
use App\Domain\Attendance\Migration\PunchTimeSpecifiedBackfiller;
use App\Domain\EventSourcing\Rebuild\ReadModelRebuilder;
use App\Services\EventSourcing\ReadModelRebuildRunService;
use Illuminate\Console\Command;
use Throwable;

/**
 * 過去の打刻イベントに「時刻指定」の区別(isTimeSpecified)を書き込む運用コマンド
 * (変更セット 20261224-punch-time-specified 決定3)。一回限りで、本番の実行の記録の後も残してよいが、
 * 再実行しても修正済みの行は触らない(冪等)。
 *
 * - 既定は試し実行(対象の件数と内容を出すだけ。何も書き換えない)。`--execute`で実行する。
 * - 実行: 書き換えがあるときはバックアップ表を作ってから stored_events を書き換え、ReadModelを作り直して検証する。
 *   検証が合わなければ作り直しは戻る(バックアップ表とイベントの書き換えは残る)。再実行では、イベントが設定済みで
 *   ReadModelがイベントと食い違っている場合(検証失敗後の状態)だけ、書き換えずに作り直しと検証を行う。
 *   食い違いが無ければ「対象なし」で何も変更しない。
 * - 記録・心拍・メンテナンス・排他は`read-models:rebuild`と同じ仕組みを使う。
 */
#[AdminExecutable(label: '打刻の時刻指定の区別(過去データの作り直し)')]
class BackfillAttendancePunchTimeSpecifiedCommand extends Command
{
    protected $signature = 'attendance:backfill-punch-time-specified
        {--execute : 過去の打刻イベントを書き換えて作り直す(省略時は試し実行で、何も変更しない)}';

    protected $description = '過去の打刻イベントに isTimeSpecified を書き込む(訂正=true、web は秒0ならtrue・秒ありならfalse、端末・system・integration=false、それ以外の旧い値は null のまま)し、ReadModelを作り直して検証する。'
        .'既定は試し実行(--execute で実行)。実行中は全利用者がメンテナンス中(全API 503)になる。日次バッチの時刻(1:00〜2:20)を避けて実行すること。本番の実行はユーザーの明示的な許可を得てから。';

    public function handle(PunchTimeSpecifiedBackfiller $backfiller, ReadModelRebuildRunService $runService): int
    {
        $execute = (bool) $this->option('execute');
        $dryRun = ! $execute;
        $startedAt = microtime(true);
        $commandName = ReadModelRebuildRunService::BACKFILL_PUNCH_TIME_SPECIFIED_COMMAND_NAME;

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
            $summary = $backfiller->migrate($dryRun, $startedAt);
        } catch (Throwable $e) {
            report($e);
            $message = '時刻指定の区別を書き込めませんでした: '.$e->getMessage()
                .' 作り直しは戻しています。過去イベントの書き換えが済んでいる場合は、バックアップ表から戻せます(補正ログ stored_event_corrections を参照)。';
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
        $counts = $summary['counts'];
        $this->line(sprintf(
            '対象: 訂正=true %d 件・記録=true %d 件・記録=false %d 件・判別できない旧値は変更しない %d 件・設定済み %d 件',
            $counts['corrected_true'], $counts['recorded_true'], $counts['recorded_false'], $counts['recorded_untouched'], $counts['already_set'],
        ));
        $this->line(sprintf('web の記録で秒0の件数: %d 件(秒ありの件数: %d 件)', $counts['web_zero_seconds'], $counts['web_nonzero_seconds']));
        $this->line('重複して記録された打刻のイベント(取り除く): '.count($summary['duplicates']).' 件');
        if ($summary['duplicates'] !== []) {
            $this->table(
                ['stored_event.id(記録)', '打刻ID', '訂正のイベント(stored_event.id)'],
                array_map(fn (array $row) => [$row['stored_event_id'], $row['punch_id'], $row['corrected_event_id']], $summary['duplicates']),
            );
        }

        if ($summary['by_source'] !== []) {
            $rows = [];
            foreach ($summary['by_source'] as $source => $results) {
                $rows[] = [$source, $results['true'] ?? 0, $results['false'] ?? 0, $results['untouched'] ?? 0];
            }
            $this->table(['入力元(source)', 'true', 'false', '変更しない(null)'], $rows);
        }

        if ($summary['unchanged_sources'] !== []) {
            $this->line('判別できない旧値(変更しない・null のまま): '.implode(', ', array_map(
                fn ($source, $count) => $source.'='.$count,
                array_keys($summary['unchanged_sources']),
                array_values($summary['unchanged_sources']),
            )));
        }

        if ($summary['status'] === 'blocked') {
            $this->error('問題があるため止めました(何も変更していません)。');
            foreach (array_slice($summary['problems'], 0, 50) as $problem) {
                $this->line(' - '.$problem);
            }

            return;
        }
        if ($summary['status'] === 'nothing') {
            $this->info('対象なし(設定済み、または判別できる対象が無い)。何も変更していません。');

            return;
        }
        if ($summary['status'] === 'mismatch') {
            $this->warn('ReadModelがイベントと食い違っています。--execute で作り直します(イベントは変更しません)。');
            $this->line('食い違いのある打刻: '.$summary['mismatch_count'].' 件');
            if ($summary['dry_run']) {
                $this->printNonPunchDiagnostics($summary);
                $this->printActorMismatches($summary);
                $this->line('ReadModelの作り直しの差分(試し実行): 変更のあったテーブル '.$summary['changed_tables'].' 件');
            }

            return;
        }

        if ($summary['rewrites'] !== []) {
            $this->table(
                ['stored_event.id', 'イベント', '入力元(source)', 'is_time_specified'],
                array_map(fn (array $row) => [$row['stored_event_id'], $row['event_class'], $row['source'] ?? '-', $row['is_time_specified'] ? 'true' : 'false'], $summary['rewrites']),
            );
        }

        if ($summary['dry_run']) {
            $this->printNonPunchDiagnostics($summary);
            $this->printActorMismatches($summary);
            $this->info('試し実行(データは変更していません。--execute で書き換えて作り直します)');
            $this->line('ReadModelの作り直しの差分(試し実行): 変更のあったテーブル '.$summary['changed_tables'].' 件');

            return;
        }

        if ($summary['backup_table'] === null) {
            $this->info('イベントは設定済みのため書き換えず、ReadModelをイベントから作り直して検証しました。');
        } else {
            $this->info('過去の打刻イベントに isTimeSpecified を書き込み、ReadModelを作り直して検証しました。');
            $this->line('バックアップ表: '.$summary['backup_table']);
        }
        $this->line('ReadModelの作り直し: 変更のあったテーブル '.$summary['changed_tables'].' 件');
        $this->table(
            ['テーブル', '前', '後', '変更'],
            array_map(fn (array $row) => [$row['table'], $row['before'], $row['after'], $row['changed'] ? '変更あり' : ''], $summary['tables']),
        );
    }

    /**
     * 打刻以外のテーブルが変わる場合の警告と、テーブルごとの診断(行ID・列名。値は出さない)。
     *
     * @param  array<string, mixed>  $summary
     */
    private function printNonPunchDiagnostics(array $summary): void
    {
        if ($summary['diagnostics'] === []) {
            return;
        }
        foreach ($summary['warnings'] as $warning) {
            $this->warn($warning);
        }
        foreach ($summary['diagnostics'] as $line) {
            $this->line(' - '.$line);
        }
    }

    /**
     * 作り直しの結果、操作した利用者(actor_user_id)が想定と違う打刻の警告(試し実行)。
     *
     * @param  array<string, mixed>  $summary
     */
    private function printActorMismatches(array $summary): void
    {
        if ($summary['actor_mismatches'] === []) {
            return;
        }
        $this->warn(PunchTimeSpecifiedBackfiller::ACTOR_WARNING);
        foreach ($summary['actor_mismatches'] as $row) {
            $actual = $row['row_exists'] ? ($row['actual'] ?? '空') : '行なし';
            $this->line(" - 打刻 {$row['punch_id']}: actor_user_id の期待 {$row['expected']}、実際 {$actual}");
        }
    }
}
