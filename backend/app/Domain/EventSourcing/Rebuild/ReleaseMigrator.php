<?php

namespace App\Domain\EventSourcing\Rebuild;

use App\Domain\EventSourcing\Correction\StoredEventCorrector;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * リリース移行(`events:migrate-release`)の統括役: 旧形式のデータの6つの検出器を、1つのトランザクションで順に補正し、
 * ReadModelを1回だけ作り直して検証する(docs/changesets/20261129-migration-review-fixes 論点高1・構成)。
 *
 * 手順:
 * 0. 事前検査(書き込みなし): タイムゾーンの設定の出力と警告(`ReleaseTimeZoneCheck`・止めない)。
 *    事前条件: snapshots に行が無い・削除の補正ログが無い。
 * 1. 計画(読み取りのみ): 真偽値・一括操作・利用者・Drafted・特別休暇の種別・付与ルール。補えない行・対応表に無い行があれば止める。
 *    保留が無ければ「対象なし」(冪等)。
 * 2. 本実行なら、トランザクションの前に `stored_events`・`stored_event_corrections` の全件のバックアップ表を1組作る。
 * 3. トランザクション(段の順序は固定): (1)真偽値 → (2)一括操作+利用者(計画を書き換えの後に取り直す。試し実行後の値の照合のため)
 *    → (3)Drafted のバックオフィス設定 → (4)付与ルール+特別休暇の種別(番号の振り直しを1回で行う)
 *    → 6つの検出器を全て処理対象として `ReadModelRebuilder::rebuild` を1回 → 検証(変わった表の和・段の内容・孤児の除外)。
 *    孤児行(外部キーの参照先が無い行。イベントから導出できないため作り直しで消える)は、作り直しの前に表ごとに数え、
 *    比較は孤児を除いて取る(`ReleaseReadModelChanges::excludeOrphans`)。
 * 4. 試し実行はロールバック。本実行は合格ならコミット、失敗なら全て戻す(バックアップ表は残る)。
 *
 * 1つのトランザクションの中ではDDL・TRUNCATEを発行しない(MySQLの暗黙コミット)。
 */
final class ReleaseMigrator
{
    public const BACKUP_PREFIX = 'stored_events_backup_release_';

    public const CORRECTIONS_BACKUP_PREFIX = 'stored_event_corrections_backup_release_';

    /** @var list<string> 直近の migrate() で作ったバックアップ表の名前(失敗後の案内に使う。作っていなければ空)。 */
    private array $backupTables = [];

    public function __construct(
        private readonly BooleanPropertyMigrator $boolean,
        private readonly CalendarBulkOperationTargetIdMigrator $bulk,
        private readonly UserSettingsAtReplayMigrator $user,
        private readonly WorkflowDraftedBackOfficeSettingsMigrator $drafted,
        private readonly GrantRuleBackfillMigrator $grant,
        private readonly SpecialLeaveTypeBackfillMigrator $special,
        private readonly ReadModelRebuilder $rebuilder,
        private readonly EventStoreRebuildWriter $writer,
    ) {}

    /** @return list<string> */
    public function backupTables(): array
    {
        return $this->backupTables;
    }

    /**
     * @return array<string, mixed> 要約。status は nothing(対象なし)か done
     */
    public function migrate(bool $dryRun, float $startedAt): array
    {
        $this->backupTables = [];
        $timeZone = ReleaseTimeZoneCheck::check();
        $this->assertPreconditions();

        $pending = RebuildBlockers::pending();
        if ($pending === []) {
            return ['status' => 'nothing', 'dry_run' => $dryRun, 'timezone' => $timeZone, 'stages' => [], 'backup_tables' => [], 'tables' => [], 'orphans' => [], 'changed_tables' => 0, 'changed_table_names' => [], 'auto_increment' => null];
        }
        ReadModelRebuilder::heartbeat();

        // 1. 計画(読み取りのみ・書き込む前)。
        $booleanPlan = $this->boolean->plan();
        $bulkPlan = $this->bulk->plan();
        $userPlan = $this->user->plan();
        $draftedPlan = $this->drafted->plan();
        $specialPlan = $this->special->plan([]);
        $grantPlan = $this->grant->plan($specialPlan['map']);
        ReadModelRebuilder::heartbeat();

        $this->boolean->assertExecutable($booleanPlan);
        $this->bulk->assertExecutable($bulkPlan);
        $this->user->assertExecutable($userPlan);

        $stages = [
            'boolean' => $this->boolean->summarize($booleanPlan, $dryRun),
            'bulk' => ['events' => count($bulkPlan['events'])],
            'user' => ['events' => count($userPlan['events']), 'unresolved' => count($userPlan['unresolved'])],
            'drafted' => ['events' => count($draftedPlan['events'])],
            'grant' => ['events' => count($grantPlan['events']), 'counts' => $grantPlan['counts']],
            'special' => ['events' => count($specialPlan['events']), 'counts' => $specialPlan['counts']],
        ];
        $hasWork = $booleanPlan['target_count'] > 0 || $bulkPlan['events'] !== [] || $userPlan['events'] !== []
            || $draftedPlan['events'] !== [] || $grantPlan['events'] !== [] || $specialPlan['events'] !== [] || $specialPlan['counts']['references'] > 0;
        if (! $hasWork) {
            throw new RuntimeException('旧形式のデータの保留が残っていますが、補正の計画が空です(原因を確かめてください): '.implode(' / ', array_keys($pending)));
        }
        $allowed = $this->allowedChanged();

        // 2. 本実行なら、トランザクションの前に全件のバックアップ表を作る(検査はすべて済ませた後)。
        if (! $dryRun) {
            $this->createBackups();
            ReadModelRebuilder::heartbeat();
        }

        // 3. トランザクション。補正ログに書くバックアップ表の名前(試し実行は'(試し実行)')。
        $label = $dryRun ? '(試し実行)' : $this->backupTables[0];
        $this->bulk->useBackupTable($label);
        $this->user->useBackupTable($label);
        $this->drafted->useBackupTable($label);

        $limitSeconds = (int) config('read_model_rebuild.time_limit_minutes', 180) * 60;
        Schema::disableForeignKeyConstraints();
        $level = DB::transactionLevel();
        try {
            DB::beginTransaction();

            $sourcesBefore = $this->calendarSourcesWithoutIds();
            $bulkBefore = $this->bulk->captureRows();

            // 孤児行(作り直しで消える行)を表ごとに数え、孤児を除いた内容のハッシュを作り直しの前に取る。
            $orphans = (new ReadModelOrphans)->counts($this->rebuilder->existingTables());
            $orphanFreeBefore = [];
            foreach (array_keys($orphans) as $table) {
                $orphanFreeBefore[$table] = (new ReadModelFingerprinter)->fingerprint($table, true)['hash'];
            }

            // (1) 真偽値
            $this->boolean->rewriteAll($this->boolean->plan(), $startedAt);
            ReadModelRebuilder::heartbeat();

            // (2) 一括操作の対象行の番号+利用者の設定値(書き換えの後に取り直す)
            $bulkPlan = $this->bulk->plan();
            $userPlan = $this->user->plan();
            $this->bulk->assertExecutable($bulkPlan);
            $this->user->assertExecutable($userPlan);
            $this->bulk->rewriteAll($bulkPlan);
            $this->user->rewriteAll($userPlan);
            ReadModelRebuilder::heartbeat();

            // (3) 申請時点のバックオフィスの設定(Drafted)
            $draftedPlan = $this->drafted->plan();
            $this->drafted->rewriteAll($draftedPlan);
            ReadModelRebuilder::heartbeat();

            // (4) 付与ルール+特別休暇の種別。新しいイベントを1回の番号の振り直しで書く。
            $events = $this->mergeByCreatedAt($grantPlan['events'], $specialPlan['events']);
            $this->special->renumber($events, $startedAt, $limitSeconds);
            ReadModelRebuilder::heartbeat();
            $this->rebuilder->assertWithinTimeLimit($startedAt, $limitSeconds);

            // 作り直し(6つの検出器を全て処理対象にして1回)。
            $readModels = $this->rebuilder->rebuild(false, $startedAt, array_keys(RebuildBlockers::detectors()));
            $remaining = RebuildBlockers::pending();
            if ($remaining !== []) {
                throw new RuntimeException('作り直しの後も旧形式のデータが残っています: '.implode(' / ', array_keys($remaining)));
            }

            // 検証(孤児を除いて比べる。許可された表は段の検証に任せる)
            $orphanAfter = [];
            foreach (array_keys($orphans) as $table) {
                $orphanAfter[$table] = (new ReadModelFingerprinter)->fingerprint($table)['hash'];
            }
            $adjusted = ReleaseReadModelChanges::excludeOrphans($readModels['tables'], $orphans, $orphanFreeBefore, $orphanAfter, $allowed);
            $sourcesAfter = $this->calendarSourcesWithoutIds();
            $violations = [...$adjusted['violations'], ...ReleaseReadModelChanges::violations(
                $adjusted['rows'],
                $allowed,
                [ReleaseReadModelChanges::CALENDAR_SOURCES => $sourcesBefore === $sourcesAfter],
            )];
            if ($violations !== []) {
                throw new RuntimeException('検証に失敗しました(想定外の表の変化): '.implode(' / ', $violations));
            }
            $this->user->assertAccountsUnchanged($readModels);
            $this->bulk->verify($bulkPlan, $bulkBefore, $this->bulk->captureRows());
            $draftedRows = $this->drafted->verifyRows($draftedPlan);
            $mismatch = [...$this->grant->mismatchedTables($grantPlan), ...$this->special->mismatchedTables($specialPlan)];
            if ($mismatch !== []) {
                throw new RuntimeException('作り直しの結果が移行の前の内容と一致しません(検証に失敗): '.implode(', ', $mismatch));
            }

            $changed = array_values(array_map(
                fn (array $row) => $row['table'],
                array_filter($adjusted['rows'], fn (array $row) => $row['changed']),
            ));
            $stages['drafted']['backoffice_rows'] = $draftedRows;

            if ($dryRun) {
                DB::rollBack();
            } else {
                DB::commit();
            }
        } catch (Throwable $e) {
            while (DB::transactionLevel() > $level) {
                DB::rollBack();
            }
            throw $e;
        } finally {
            Schema::enableForeignKeyConstraints();
        }

        // 番号を振り直した後の採番値を合わせる(トランザクションの外。MySQL 5.7 の AUTO_INCREMENT)。
        $autoIncrement = StoredEventAutoIncrement::forCurrentConnection()->sync();

        return [
            'status' => 'done',
            'dry_run' => $dryRun,
            'timezone' => $timeZone,
            'stages' => $stages,
            'backup_tables' => $this->backupTables,
            'tables' => $readModels['tables'],
            'orphans' => $orphans,
            'changed_tables' => count($changed),
            'changed_table_names' => $changed,
            'auto_increment' => $autoIncrement,
        ];
    }

    /** 各段が許可する表の和(`ReleaseReadModelChanges` の検査と合わせる)。 */
    private function allowedChanged(): array
    {
        return array_values(array_unique([
            CalendarBulkOperationTargetIdMigrator::TARGET_TABLE,
            WorkflowDraftedBackOfficeSettingsMigrator::TABLE,
            ...GrantRuleSignatures::TABLES,
            ...SpecialLeaveTypeSignatures::TABLES,
        ]));
    }

    private function assertPreconditions(): void
    {
        // 時刻列の ON UPDATE が残っていれば止める(migration 2026_12_04_000020 が先。自己代入は防御として別に入れている)。
        $onUpdate = StoredEventTimestampColumns::onUpdateColumnsInDatabase(DB::connection()->getDriverName());
        if ($onUpdate !== []) {
            throw new RuntimeException('時刻列に ON UPDATE CURRENT_TIMESTAMP が付いています('.implode(', ', $onUpdate).')。'
                .'先に migration(2026_12_04_000020_remove_on_update_from_event_timestamps)を実行してください。何も変更していません。');
        }
        $this->grant->assertNoSnapshots();
        $this->grant->assertNoDeleteCorrections();
    }

    /**
     * バックアップ表(`stored_events`・`stored_event_corrections` の全件の複写)を1組作る。名前は秒と乱数で衝突を避ける。
     */
    private function createBackups(): void
    {
        $stamp = now()->format('YmdHis').'_'.Str::lower(Str::random(4));
        $events = self::BACKUP_PREFIX.$stamp;
        $corrections = self::CORRECTIONS_BACKUP_PREFIX.$stamp;
        foreach ([$events, $corrections] as $name) {
            if (Schema::hasTable($name)) {
                throw new RuntimeException("バックアップ表 {$name} が既に存在します。");
            }
        }

        $mysql = DB::connection()->getDriverName() === 'mysql';
        if ($mysql) {
            DB::statement("CREATE TABLE `{$events}` LIKE `stored_events`");
            DB::statement("CREATE TABLE `{$corrections}` LIKE `".StoredEventCorrector::LOG_TABLE.'`');
        } else {
            // SQLiteには LIKE が無いので、作り直し用の表と同じ構造で作る。
            $this->writer->write([], $events);
            DB::statement("CREATE TABLE {$corrections} AS SELECT * FROM ".StoredEventCorrector::LOG_TABLE.' WHERE 1 = 0');
        }
        $this->backupTables = [$events, $corrections];

        $columns = 'id, aggregate_uuid, aggregate_version, event_version, event_class, event_properties, meta_data, created_at';
        DB::statement("INSERT INTO {$events} ({$columns}) SELECT {$columns} FROM stored_events");
        DB::statement('INSERT INTO '.$corrections.' SELECT * FROM '.StoredEventCorrector::LOG_TABLE);

        $sourceCount = (int) DB::table('stored_events')->count();
        $backupCount = (int) DB::table($events)->count();
        $correctionCount = (int) DB::table(StoredEventCorrector::LOG_TABLE)->count();
        $backupCorrectionCount = (int) DB::table($corrections)->count();
        if ($sourceCount !== $backupCount || $correctionCount !== $backupCorrectionCount) {
            throw new RuntimeException("バックアップ表の行数が一致しません(stored_events {$sourceCount}・バックアップ {$backupCount}、補正ログ {$correctionCount}・バックアップ {$backupCorrectionCount})。");
        }
    }

    /**
     * 2つの計画の新しいイベントを、発生時刻の順(同じ時刻は計画の順)に並べて1つにする。
     *
     * @param  list<array<string, mixed>>  $a
     * @param  list<array<string, mixed>>  $b
     * @return list<array<string, mixed>>
     */
    private function mergeByCreatedAt(array $a, array $b): array
    {
        $merged = [...$a, ...$b];
        usort($merged, fn (array $x, array $y) => [$x['created_at']] <=> [$y['created_at']]);

        return $merged;
    }

    /**
     * 行IDの列以外の内容(`company_calendar_day_sources`)。`ReadModelFingerprinter` の正規化(時刻列の除外・
     * 自動採番の外部キーの参照先の内容への置換)に、`id` 列の除外を足したもの。行の順は内容で決める。
     *
     * @return list<string>
     */
    private function calendarSourcesWithoutIds(): array
    {
        return (new ReadModelFingerprinter)->rows(ReleaseReadModelChanges::CALENDAR_SOURCES, false, ['id']) ?? [];
    }
}
