<?php

namespace App\Domain\EventSourcing\Rebuild;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/**
 * 特別休暇の種別を、イベントから作る状態へ移す(変更セット 20261129-special-leave-type-events 論点3)。
 *
 * 手順(本実行・試し実行とも同じ。試し実行は最後にロールバックする):
 * 1. 計画(読み取りのみ): 旧い行の種別ごとに created を作り、種別IDを持つイベントの数字の参照の読み替えと、移行の後の表の期待値を作る。
 *    対象が無ければ何もしない(冪等)。保持する表(他の保留中の移行が処理する表)は、読み替えず、作り直さない。
 * 2. 本実行なら、トランザクションの前にバックアップ表を作る(数字の参照を含むイベントだけ)。
 * 3. トランザクション: 既存の行の番号を振り直し、created を発生時刻の位置に入れる(基底クラス)。payload の種別IDを読み替える
 *    (`remapPayload`)。`ReadModelRebuilder::rebuild`(この移行の検出器だけを処理対象にする。付与ルールの保留中は、その表を保持する)。
 *    検証: 旧い行・数字の参照が残らない / 変わった表が種別IDを持つ表だけ / 表の内容が期待値と一致 / 保持した表は変わらない。
 * 4. 検証が合えばコミット(試し実行はロールバック)。合わなければ全て戻す(バックアップ表は残す)。
 *
 * 付与ルールの移行とは、どちらが先でも同じ最終状態になる(付与ルールの移行は、種別が移行済みならuuid5、そうでなければ数字のまま書く)。
 */
final class SpecialLeaveTypeBackfillMigrator extends StoredEventBackfillMigrator
{
    public const BACKUP_PREFIX = 'stored_events_backup_sltypes_';

    /** @var array<string, string> 旧ID => uuid5(移行の計画。payload の読み替えに使う) */
    private array $map = [];

    public function __construct(
        private readonly SpecialLeaveTypeBackfillPlanner $planner,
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

        $preserved = RebuildBlockers::preservedTables([LegacySpecialLeaveTypeDetector::class]);
        $plan = $this->planner->plan($preserved);
        $this->map = $plan['map'];
        ReadModelRebuilder::heartbeat();

        $nothing = $plan['events'] === [] && $plan['counts']['references'] === 0;
        $summary = [
            'status' => $nothing ? 'nothing' : 'done',
            'dry_run' => $dryRun,
            'counts' => $plan['counts'],
            'event_count' => count($plan['events']),
            'mapping' => $plan['mapping'],
            'preserved_tables' => $preserved,
            'backup_table' => null,
            'tables' => [],
            'changed_tables' => 0,
            'changed_table_names' => [],
        ];
        if ($nothing) {
            return $summary;
        }

        if (! $dryRun) {
            $this->createBackup(null);
            $summary['backup_table'] = $this->backupTable;
            ReadModelRebuilder::heartbeat();
        }

        $limitSeconds = (int) config('read_model_rebuild.time_limit_minutes', 180) * 60;
        Schema::disableForeignKeyConstraints();
        $level = DB::transactionLevel();
        try {
            DB::beginTransaction();

            $this->rewriteStoredEvents($plan['events'], $startedAt, $limitSeconds);
            ReadModelRebuilder::heartbeat();
            $this->rebuilder->assertWithinTimeLimit($startedAt, $limitSeconds);

            $readModels = $this->rebuilder->rebuild(false, $startedAt, [LegacySpecialLeaveTypeDetector::class]);
            $remaining = (new LegacySpecialLeaveTypeDetector)->count();
            if ($remaining !== 0) {
                throw new RuntimeException("作り直しの後も旧い種別の行・数字の参照が{$remaining}件残っています。");
            }
            $summary['tables'] = $readModels['tables'];
            $summary['changed_tables'] = $readModels['changed_tables'];
            $changed = array_values(array_map(
                fn (array $row) => $row['table'],
                array_filter($readModels['tables'], fn (array $row) => $row['changed']),
            ));
            $summary['changed_table_names'] = $changed;

            $unexpected = array_values(array_diff($changed, SpecialLeaveTypeSignatures::TABLES));
            if ($unexpected !== []) {
                throw new RuntimeException('特別休暇の種別以外のテーブルが変わりました(検証に失敗): '.implode(', ', $unexpected));
            }

            $after = SpecialLeaveTypeSignatures::capture([], $preserved);
            $differs = array_values(array_filter(
                SpecialLeaveTypeSignatures::TABLES,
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

    /**
     * 種別IDを持つイベントの数字の参照を、uuid5 へ読み替える(対応表に無い数字は止める)。
     */
    protected function remapPayload(string $eventClass, string $json, array $targets): ?string
    {
        $changed = null;
        $payload = json_decode($json, true);
        if (is_array($payload) && SpecialLeaveTypeReferences::concerns($eventClass)) {
            $rewritten = SpecialLeaveTypeReferences::rewrite($eventClass, $payload, fn (mixed $value): mixed => $this->mapValue($value));
            if ($rewritten !== null) {
                $changed = json_encode($rewritten, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                $json = $changed;
            }
        }

        return parent::remapPayload($eventClass, $json, $targets) ?? $changed;
    }

    private function mapValue(mixed $value): mixed
    {
        if (! SpecialLeaveTypeIds::isLegacyNumber($value)) {
            return $value;
        }
        $key = (string) $value;
        if (! isset($this->map[$key])) {
            throw new RuntimeException("対応表に無い種別ID({$key})を読み替えられません。");
        }

        return $this->map[$key];
    }

    /**
     * リリース移行の段(4): 計画(読み取りのみ)。種別の対応表を、この移行の payload の読み替えに使うために保持する。
     *
     * @return array{events: list<array<string, mixed>>, map: array<string, string>, mapping: list<array<string, mixed>>, counts: array<string, mixed>, expected: array<string, list<string>>}
     */
    public function plan(array $preserved = []): array
    {
        $plan = $this->planner->plan($preserved);
        $this->map = $plan['map'];

        return $plan;
    }

    /**
     * リリース移行の段(4): 作り直した後、種別の表・申請の表などが移行の前の内容(読み替えたもの)と一致しない表の名前。空なら合格。
     *
     * @param  array{expected: array<string, list<string>>}  $plan
     * @return list<string>
     */
    public function mismatchedTables(array $plan): array
    {
        $after = SpecialLeaveTypeSignatures::capture([], []);

        // 特別休暇の付与ルールの表は、付与ルールの移行(`GrantRuleSignatures`。種別の対応表で読み替えた期待値)で検証する。
        // ここで同じ表を別の期待値で比べると、ルールの番号の読み替えの分だけ食い違うため、この段では比べない。
        $tables = array_values(array_diff(SpecialLeaveTypeSignatures::TABLES, [GrantRuleSignatures::SPECIAL_RULE_TABLE]));

        return array_values(array_filter(
            $tables,
            fn (string $table) => $after[$table] !== $plan['expected'][$table],
        ));
    }
}
