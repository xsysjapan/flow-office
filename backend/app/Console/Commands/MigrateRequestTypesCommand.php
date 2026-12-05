<?php

namespace App\Console\Commands;

use App\Console\Attributes\AdminExecutable;
use App\Console\CurrentAdminCommandRun;
use App\Domain\EventSourcing\Migration\RequestTypeEventMigrator;
use App\Domain\EventSourcing\Rebuild\ReadModelRebuilder;
use App\Services\EventSourcing\ReadModelRebuildRunService;
use Illuminate\Console\Command;
use Throwable;

/**
 * 旧形式の申請種別(作成イベントの無い行・整数のID)を、イベントから作る状態へ移す運用コマンド
 * (変更セット 20261205-request-type-events 論点2・3。docs/27-release-runbook.md 3.16)。一回限りで、本番の実行の記録の後に削除する。
 *
 * - 既定は試し実行(計画と問題を出すだけ。何も書き換えない)。`--execute`で、バックアップ表を作ったうえで実行する。
 * - 問題(code の欠落・重複、request_types に無い整数のID、requestTypeCode と code の食い違い)があれば、何も書かずに止める。
 * - 検証が合わなければ、トランザクションの部分は全て戻る(バックアップ表は残る)。対象が無ければ何もしない(2回目以降)。
 * - 記録・心拍・メンテナンス・排他は`read-models:rebuild`と同じ仕組みを使う。
 */
#[AdminExecutable(label: '申請種別のイベント化(移行)')]
class MigrateRequestTypesCommand extends Command
{
    protected $signature = 'events:migrate-request-types
        {--execute : 移行を実行する(省略時は試し実行で、何も変更しない)}';

    protected $description = '旧形式の申請種別(作成イベントの無い行・整数の requestTypeId)に、作成のイベントを追記し、過去の起票イベントの requestTypeId をUUIDに書き換え、ReadModelを作り直して検証する。'
        .'既定は試し実行(計画と問題を出すだけ)。--execute で実行する。実行中は全利用者がメンテナンス中(全API 503)になる。'
        .'日次バッチの時刻(1:00〜2:20)を避けて実行すること。本番の実行はユーザーの明示的な許可を得てから。';

    public function handle(RequestTypeEventMigrator $migrator, ReadModelRebuildRunService $runService): int
    {
        $execute = (bool) $this->option('execute');
        $dryRun = ! $execute;
        $startedAt = microtime(true);

        $run = CurrentAdminCommandRun::get();
        $direct = $run === null;
        if ($direct) {
            $run = $runService->startDirectRun($dryRun, ReadModelRebuildRunService::MIGRATE_REQUEST_TYPES_COMMAND_NAME);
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
                .($backup !== null ? " 作り直しとイベントの追記は戻しました。過去の起票イベントの書き換えは済んでいます(バックアップ表 {$backup} が残っています。再実行できます)。" : ' 何も変更していません。');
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
        $this->line("対象: 申請種別 {$counts['request_type_rows']} 件・作成イベントの追記 {$counts['created_events']} 件・起票イベントの requestTypeId の書き換え {$counts['rewrites']} 件");

        if ($summary['status'] === 'blocked') {
            $this->error('問題があるため止めました(何も変更していません。推測で補わず、原因を確認してください)。');
            foreach (array_slice($summary['problems'], 0, 50) as $problem) {
                $this->line(' - '.$problem);
            }
            if (count($summary['problems']) > 50) {
                $this->line('(問題は先頭 50 件のみ表示)');
            }

            return;
        }
        if ($summary['status'] === 'nothing') {
            $this->info('対象なし(整数のIDの行も、作成イベントの無い行も無い)。何も変更していません。');

            return;
        }

        $this->table(['旧ID', 'code', '新しいID(集約ID)'], array_map(
            fn (array $row) => [$row['old'], $row['code'], $row['uuid']],
            array_slice($summary['mapping'], 0, 50),
        ));

        if ($summary['dry_run']) {
            $this->info('試し実行(データは変更していません。--execute で移行します)');

            return;
        }

        $this->info('起票イベントの requestTypeId を書き換え、作成イベントを追記し、ReadModelを作り直して、移行の前の内容と一致することを確かめました。');
        if ($summary['backup_table'] !== null) {
            $this->line('バックアップ表: '.$summary['backup_table']);
        }
        $this->line('ReadModelの作り直し: 変更のあったテーブル '.$summary['changed_tables'].' 件');
        $this->table(
            ['テーブル', '前', '後', '変更'],
            array_map(fn (array $row) => [$row['table'], $row['before'], $row['after'], $row['changed'] ? '変更あり' : ''], $summary['tables']),
        );
    }
}
