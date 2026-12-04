<?php

namespace App\Domain\EventSourcing\Rebuild;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/**
 * 旧形式の付与ルール・付与表の行に、作成・版の公開のイベントを作り、ReadModelを作り直して検証する
 * (docs/changesets/20261128-grant-rules-events 論点3b。`data-correction`の「別の方式」: 1つのトランザクションで書き換え・作り直し・検証)。
 *
 * 手順(本実行・試し実行とも同じ。試し実行は最後にロールバックする):
 * 1. 計画(読み取りのみ): 親のイベントが無い行から、イベントと、移行の後の内容の期待値を作る。対象が無ければ何もしない(冪等)。
 * 2. 本実行なら、トランザクションの前に stored_events のバックアップ表を作る。
 * 3. トランザクション: 既存の行のidを新しい番号と重ならない範囲へずらす → 発生時刻の位置に新しいイベントを入れて番号を振り直す
 *    (既存の行の`stored_events.id`・`meta_data`の参照・補正ログの`stored_event_id`を付け替える)→ 新しいイベントを書く →
 *    親のイベントが無い行が0件か → `ReadModelRebuilder::rebuild`(移行の中からだけ、旧形式の行の拒否を外す)→ 内容の検証。
 * 4. 検証が合えばコミット(試し実行はロールバック)。合わなければ全て戻す(バックアップ表は残す)。
 *
 * トランザクションの中ではDDL・TRUNCATEを発行しない(MySQLの暗黙コミット)。書き換えるのは stored_events(id・meta_data・追加)と
 * stored_event_corrections(stored_event_id)だけ。移行のイベントは作らない(作成・版の公開のイベントを過去の時刻で記録する)。
 */
final class GrantRuleBackfillMigrator extends StoredEventBackfillMigrator
{
    public const BACKUP_PREFIX = 'stored_events_backup_grantrules_';

    public function __construct(
        private readonly GrantRuleBackfillPlanner $planner,
        ReadModelRebuilder $rebuilder,
        EventStoreRebuildWriter $writer,
    ) {
        parent::__construct($rebuilder, $writer);
    }

    protected function backupPrefix(): string
    {
        return self::BACKUP_PREFIX;
    }

    /**
     * @return array<string, mixed> 要約。status は nothing(対象なし)か done
     */
    /** 直近の移行で合わせた AUTO_INCREMENT の文(MySQLのみ。無ければ null)。 */
    public ?string $autoIncrement = null;

    public function migrate(bool $dryRun, float $startedAt): array
    {
        $this->backupTable = null;
        $this->autoIncrement = null;
        $this->assertNoSnapshots();
        $this->assertNoDeleteCorrections();
        // 他の保留(旧形式のデータ)があれば、バックアップを作る前に拒否する(リリース移行を案内する)。
        RebuildBlockers::preservedTables([LegacyGrantRuleDetector::class]);

        $plan = $this->planner->plan();
        ReadModelRebuilder::heartbeat();

        $summary = [
            'status' => $plan['events'] === [] ? 'nothing' : 'done',
            'dry_run' => $dryRun,
            'counts' => $plan['counts'],
            'event_count' => count($plan['events']),
            'mapping' => $plan['mapping'],
            'backup_table' => null,
            'tables' => [],
            'changed_tables' => 0,
            'changed_table_names' => [],
        ];
        if ($plan['events'] === []) {
            return $summary;
        }

        if (! $dryRun) {
            $this->createBackup();
            $summary['backup_table'] = $this->backupTable;
            ReadModelRebuilder::heartbeat();
        }

        $limitSeconds = (int) config('read_model_rebuild.time_limit_minutes', 180) * 60;
        // SQLiteではトランザクションの中で外部キーの検査を切れないため、先に切る(ReadModelRebuilder と同じ)。
        Schema::disableForeignKeyConstraints();
        $level = DB::transactionLevel();
        try {
            DB::beginTransaction();

            $this->rewriteStoredEvents($plan['events'], $startedAt, $limitSeconds);
            ReadModelRebuilder::heartbeat();
            $this->rebuilder->assertWithinTimeLimit($startedAt, $limitSeconds);

            // 旧い行は、作り直すまで旧いIDのままなので、検出器は作り直しの後に0になることを確かめる。
            // 作り直しの中の拒否は、この移行だけ外す(イベントを書いたあとの作り直しのため)。
            $readModels = $this->rebuilder->rebuild(false, $startedAt, [LegacyGrantRuleDetector::class]);
            $remaining = (new LegacyGrantRuleDetector)->count();
            if ($remaining !== 0) {
                throw new RuntimeException("作り直しの後も親のイベントが無い行が{$remaining}件残っています。");
            }
            $summary['tables'] = $readModels['tables'];
            $summary['changed_tables'] = $readModels['changed_tables'];
            $changed = array_values(array_map(
                fn (array $row) => $row['table'],
                array_filter($readModels['tables'], fn (array $row) => $row['changed']),
            ));
            $summary['changed_table_names'] = $changed;

            $unexpected = array_values(array_diff($changed, GrantRuleSignatures::TABLES));
            if ($unexpected !== []) {
                throw new RuntimeException('付与ルール・付与表以外のテーブルが変わりました(検証に失敗): '.implode(', ', $unexpected));
            }

            $after = GrantRuleSignatures::capture();
            $differs = array_values(array_filter(
                GrantRuleSignatures::TABLES,
                fn (string $table) => $after[$table] !== $plan['expected'][$table],
            ));
            if ($differs !== []) {
                throw new RuntimeException('作り直しの結果が移行の前の内容と一致しません(検証に失敗): '.implode(', ', $differs));
            }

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
        $this->autoIncrement = StoredEventAutoIncrement::forCurrentConnection()->sync();

        return $summary;
    }

    /** リリース移行の段(4): 計画(読み取りのみ)。種別の対応表は特別休暇の計画から渡す(期待値の読み替えに使う)。 */
    public function plan(array $typeMap): array
    {
        return $this->planner->plan($typeMap);
    }

    /**
     * リリース移行の段(4): 作り直した後、付与ルール・付与表の内容が移行の前の内容(読み替えたもの)と一致する表の一覧(一致しない表の名前)。
     * 空なら合格。作り直した後に呼ぶ。
     *
     * @param  array{expected: array<string, list<string>>}  $plan
     * @return list<string>
     */
    public function mismatchedTables(array $plan): array
    {
        $after = GrantRuleSignatures::capture();

        return array_values(array_filter(
            GrantRuleSignatures::TABLES,
            fn (string $table) => $after[$table] !== $plan['expected'][$table],
        ));
    }
}
