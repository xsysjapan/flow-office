<?php

namespace App\Console\Commands;

use App\Console\Attributes\AdminExecutable;
use App\Console\CurrentAdminCommandRun;
use App\Domain\EventSourcing\Rebuild\ReadModelRebuilder;
use App\Domain\EventSourcing\Rebuild\ReleaseMigrator;
use App\Domain\EventSourcing\Rebuild\ReleaseTimeZoneCheck;
use App\Services\EventSourcing\CorrectionPendingService;
use App\Services\EventSourcing\ReadModelRebuildRunService;
use Illuminate\Console\Command;
use Throwable;

/**
 * リリース移行: 旧形式のデータの6つの検出器(真偽値・利用者の設定値・一括操作・付与ルール・特別休暇の種別・Drafted)を、
 * 1つのトランザクションで順に補正し、ReadModelを1回作り直して検証する運用コマンド
 * (docs/changesets/20261129-migration-review-fixes 論点高1)。
 *
 * - 既定は試し実行(段ごとの要約を出し、作り直しと検証まで行ってロールバックする)。`--execute`で本実行する。
 * - 本実行は、補正の前に stored_events・補正ログの全件のバックアップ表を作る。失敗したら全て戻す(バックアップ表は残る)。
 * - 保留が無ければ「対象なし」(2回目以降は何もしない)。成功したら補正待ちの記録を消す(`CorrectionPendingService::forget()`)。
 * - 記録・心拍・メンテナンス・排他は`read-models:rebuild`と同じ仕組みを使う。
 */
#[AdminExecutable(label: 'リリース移行(旧形式のデータの一括補正)')]
class MigrateReleaseCommand extends Command
{
    protected $signature = 'events:migrate-release
        {--execute : 移行を実行する(省略時は試し実行で、何も変更しない)}';

    protected $description = '旧形式のデータ(真偽値の項目名・利用者の設定値・一括操作の対象行・付与ルール・特別休暇の種別・申請時点の設定)を1回で補正し、ReadModelを作り直して検証する。'
        .'既定は試し実行(段ごとの要約・作り直しと検証まで行い、ロールバックする)。--execute で実行する。実行中は全利用者がメンテナンス中(全API 503)になる。'
        .'日次バッチの時刻(1:00〜2:20)を避けて実行すること。';

    public function handle(ReleaseMigrator $migrator, ReadModelRebuildRunService $runService, CorrectionPendingService $correctionPending): int
    {
        $execute = (bool) $this->option('execute');
        $dryRun = ! $execute;
        $startedAt = microtime(true);

        $run = CurrentAdminCommandRun::get();
        $direct = $run === null;
        if ($direct) {
            $run = $runService->startDirectRun($dryRun, ReadModelRebuildRunService::RELEASE_COMMAND_NAME);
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
            // 付与予定の判定の実行中は、補正と並べない(実行の前に検査する)。
            if ($runService->isAssessmentActive()) {
                throw new \RuntimeException(ReadModelRebuildRunService::ASSESSMENT_ACTIVE_MESSAGE);
            }
            $wait = (int) config('read_model_rebuild.claim_wait_seconds', 60);
            // 実行中の書き込み(他のリクエスト)が済むのを待つのは、書き込む本実行だけ。
            if ($execute && $wait > 0) {
                sleep($wait);
            }

            // 事前検査: タイムゾーンの設定を作り直しの前に出す(警告は止めない)。
            $this->printTimeZone(ReleaseTimeZoneCheck::check());
            $summary = $migrator->migrate($dryRun, $startedAt);
        } catch (Throwable $e) {
            report($e);
            $backups = $migrator->backupTables();
            $message = 'リリース移行を実行できませんでした: '.$e->getMessage()
                .($backups !== [] ? ' ロールバックしたため、stored_events・ReadModelは変わっていません(バックアップ表 '.implode(', ', $backups).' は残っています)。' : ' 何も変更していません。');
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
        if ($execute && $summary['status'] === 'done') {
            $correctionPending->forget();
        }

        $this->printResult($summary);

        return self::SUCCESS;
    }

    /** @param  array{lines: list<string>, warnings: list<string>}  $timeZone */
    private function printTimeZone(array $timeZone): void
    {
        $this->line('タイムゾーンの確認(事前検査):');
        foreach ($timeZone['lines'] as $line) {
            $this->line('  '.$line);
        }
        foreach ($timeZone['warnings'] as $warning) {
            $this->warn('  警告: '.$warning);
        }
    }

    /** @param  array<string, int>  $orphans  表 => 孤児行の数 */
    private function printOrphans(array $orphans): void
    {
        foreach ($orphans as $table => $count) {
            $this->line("孤児 {$count} 行({$table}): イベントから導出できないため作り直しで消えます。");
        }
        if ($orphans === []) {
            $this->line('孤児行: なし');
        }
    }

    /** @param  array<string, mixed>  $summary */
    private function printResult(array $summary): void
    {
        if ($summary['status'] === 'nothing') {
            $this->info('対象なし(旧形式のデータの保留が無い)。何も変更していません。');

            return;
        }

        $this->line('段ごとの要約(順に: 真偽値 -> 一括操作・利用者 -> 申請時点のバックオフィス設定 -> 付与ルール・特別休暇の種別):');
        $stages = $summary['stages'];
        $this->table(['段', '内容'], [
            ['1. 真偽値の項目名', "書き換え {$stages['boolean']['target_count']} 件・補う {$stages['boolean']['filled_count']} 件"],
            ['2. 一括操作の対象行', "書き換え {$stages['bulk']['events']} 件"],
            ['2. 利用者の設定値', "書き換え {$stages['user']['events']} 件・補えない {$stages['user']['unresolved']} 件"],
            ['3. 申請時点のバックオフィス設定', "書き換え {$stages['drafted']['events']} 件"],
            ['4. 付与ルール', "作るイベント {$stages['grant']['events']} 件"],
            ['4. 特別休暇の種別', "作るイベント {$stages['special']['events']} 件・書き換え対象の参照 {$stages['special']['counts']['references']} 件"],
        ]);

        $this->printOrphans($summary['orphans']);
        if ($summary['auto_increment'] !== null) {
            $this->line('AUTO_INCREMENT の同期(コミットの後・MySQL): '.$summary['auto_increment']);
        }

        if ($summary['dry_run']) {
            $this->info('試し実行(データは変更していません。作り直しと検証まで行い、ロールバックしました。--execute で本実行します)');
            $this->line('変更のあったテーブル: '.$summary['changed_tables'].' 件(試し実行の結果)');

            return;
        }

        $this->info('補正し、ReadModelを1回作り直して、検証に合格しました。');
        $this->line('バックアップ表: '.implode(', ', $summary['backup_tables']));
        $this->line('ReadModelの作り直し: 変更のあったテーブル '.$summary['changed_tables'].' 件');
        $this->table(
            ['テーブル', '前', '後', '変更'],
            array_map(fn (array $row) => [$row['table'], $row['before'], $row['after'], $row['changed'] ? '変更あり' : ''], $summary['tables']),
        );
    }
}
