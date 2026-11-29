<?php

namespace App\Domain\EventSourcing\Rebuild;

use App\Domain\Attendance\Events\HolidayCalendarSourceSyncReverted;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Spatie\EventSourcing\Enums\MetaData;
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
final class GrantRuleBackfillMigrator
{
    public const BACKUP_PREFIX = 'stored_events_backup_grantrules_';

    private const CHUNK = 500;

    private ?string $backupTable = null;

    public function __construct(
        private readonly GrantRuleBackfillPlanner $planner,
        private readonly ReadModelRebuilder $rebuilder,
        private readonly EventStoreRebuildWriter $writer,
    ) {}

    /** 直近の migrate() で作ったバックアップ表の名前(作っていなければnull)。 */
    public function backupTable(): ?string
    {
        return $this->backupTable;
    }

    /**
     * @return array<string, mixed> 要約。status は nothing(対象なし)か done
     */
    public function migrate(bool $dryRun, float $startedAt): array
    {
        $this->backupTable = null;
        $this->assertNoSnapshots();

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

            $this->rewriteStoredEvents($plan, $startedAt, $limitSeconds);
            ReadModelRebuilder::heartbeat();
            $this->rebuilder->assertWithinTimeLimit($startedAt, $limitSeconds);

            // 旧い行は、作り直すまで旧いIDのままなので、検出器は作り直しの後に0になることを確かめる。
            // 作り直しの中の拒否は、この移行だけ外す(イベントを書いたあとの作り直しのため)。
            $readModels = $this->rebuilder->rebuild(false, $startedAt, true);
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

        return $summary;
    }

    /**
     * トランザクションの中で、stored_events の番号を振り直し、新しいイベントを入れる。
     *
     * @param  array<string, mixed>  $plan
     */
    private function rewriteStoredEvents(array $plan, float $startedAt, int $limitSeconds): void
    {
        $oldRows = [];
        DB::table('stored_events')->orderBy('id')->chunkById(self::CHUNK, function ($chunk) use (&$oldRows): void {
            foreach ($chunk as $row) {
                $oldRows[] = ['id' => (int) $row->id, 'created_at' => CarbonImmutable::parse((string) $row->created_at)->format('Y-m-d H:i:s')];
            }
            ReadModelRebuilder::heartbeat();
        });

        $placed = GrantRuleBackfillPlanner::place($oldRows, array_column($plan['events'], 'created_at'));
        $maxId = $oldRows === [] ? 0 : max(array_column($oldRows, 'id'));
        // 既存の行を、新しい番号(1〜total)と重ならない範囲へ一度ずらす。
        $shift = $maxId + $placed['total'] + 1;
        DB::table('stored_events')->update(['id' => DB::raw('id + '.$shift)]);

        foreach (array_chunk($oldRows, self::CHUNK) as $chunk) {
            $ids = array_map(fn (array $row) => $row['id'] + $shift, $chunk);
            $rows = DB::table('stored_events')->whereIn('id', $ids)->get(['id', 'event_class', 'event_properties', 'meta_data']);
            if ($rows->count() !== count($ids)) {
                throw new RuntimeException('番号を振り直す行が見つかりません。');
            }
            foreach ($rows as $row) {
                $target = $placed['targets'][(int) $row->id - $shift];
                $meta = $this->remapMeta(json_decode((string) $row->meta_data, true) ?? [], $placed['targets'], $target);
                $update = [
                    'id' => $target,
                    'meta_data' => json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                ];
                $properties = $this->remapPayload((string) $row->event_class, (string) $row->event_properties, $placed['targets']);
                if ($properties !== null) {
                    $update['event_properties'] = $properties;
                }
                DB::table('stored_events')->where('id', $row->id)->update($update);
            }
            ReadModelRebuilder::heartbeat();
            $this->rebuilder->assertWithinTimeLimit($startedAt, $limitSeconds);
        }

        foreach ($plan['events'] as $i => $event) {
            $id = $placed['new'][$i];
            DB::table('stored_events')->insert([
                'id' => $id,
                'aggregate_uuid' => $event['aggregate_uuid'],
                'aggregate_version' => $event['aggregate_version'],
                'event_version' => 1,
                'event_class' => $event['event_class'],
                'event_properties' => $event['event_properties'],
                'meta_data' => json_encode($event['meta'] + [MetaData::STORED_EVENT_ID => $id], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'created_at' => $event['created_at'],
            ]);
        }
        ReadModelRebuilder::heartbeat();

        $this->remapCorrectionLog($placed['targets'], $shift);
    }

    /**
     * イベント本体(payload)の中の stored_events の番号を新しい番号へ付け替える。変わらなければ null。
     *
     * 対象: 取消のイベントの取り消す元のイベント(`HolidayCalendarSourceSyncReverted::revertedStoredEventId`)。
     * 2026-11-29時点で、payloadに stored_events の番号を持つイベントは、この1種類だけ(`grep -rn 'StoredEventId\|source_event_id'`で確認)。増えたらここを足す。
     *
     * @param  array<int, int>  $targets
     */
    private function remapPayload(string $eventClass, string $json, array $targets): ?string
    {
        $alias = array_search(HolidayCalendarSourceSyncReverted::class, config('event-sourcing.event_class_map'), true);
        if ($alias === false || $eventClass !== $alias) {
            return null;
        }

        $payload = json_decode($json, true) ?? [];
        $old = $payload['revertedStoredEventId'] ?? null;
        if ($old === null || ! isset($targets[(int) $old])) {
            return null;
        }
        $payload['revertedStoredEventId'] = $targets[(int) $old];

        return json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * メタデータの中の stored_events の番号(stored-event-id と、移行の元のイベントの参照)を新しい番号へ付け替える。
     *
     * @param  array<string, mixed>  $meta
     * @param  array<int, int>  $targets
     * @return array<string, mixed>
     */
    private function remapMeta(array $meta, array $targets, int $target): array
    {
        $meta[MetaData::STORED_EVENT_ID] = $target;
        $source = $meta['history-normalization']['source_event_id'] ?? null;
        if ($source !== null && isset($targets[(int) $source])) {
            $meta['history-normalization']['source_event_id'] = $targets[(int) $source];
        }

        return $meta;
    }

    /**
     * 補正ログの stored_event_id を新しい番号へ付け替える(一意制約の衝突を避けるため、いったんずらしてから書く)。
     *
     * @param  array<int, int>  $targets
     */
    private function remapCorrectionLog(array $targets, int $shift): void
    {
        if (! Schema::hasTable('stored_event_corrections')) {
            return;
        }

        $rows = DB::table('stored_event_corrections')->get(['id', 'stored_event_id'])
            ->filter(fn ($row) => isset($targets[(int) $row->stored_event_id]))
            ->values();
        foreach ($rows as $row) {
            DB::table('stored_event_corrections')->where('id', $row->id)->update(['stored_event_id' => (int) $row->stored_event_id + $shift]);
        }
        foreach ($rows as $row) {
            DB::table('stored_event_corrections')->where('id', $row->id)->update(['stored_event_id' => $targets[(int) $row->stored_event_id]]);
        }
    }

    /** トランザクションの前に、stored_events の複写(主キー・索引つき)を作る。既にあれば失敗する。 */
    private function createBackup(): void
    {
        $backup = self::BACKUP_PREFIX.now()->format('YmdHis');
        if (Schema::hasTable($backup)) {
            throw new RuntimeException("バックアップ表 {$backup} が既に存在します。");
        }

        if (DB::connection()->getDriverName() === 'mysql') {
            DB::statement("CREATE TABLE `{$backup}` LIKE `stored_events`");
        } else {
            // SQLiteには LIKE が無いので、作り直し用の表と同じ構造で作る。
            $this->writer->write([], $backup);
        }
        $this->backupTable = $backup;

        $columns = 'id, aggregate_uuid, aggregate_version, event_version, event_class, event_properties, meta_data, created_at';
        DB::statement("INSERT INTO {$backup} ({$columns}) SELECT {$columns} FROM stored_events");
    }

    /** snapshots に行があれば止める(集約のスナップショットは番号の付け替え後の履歴と一致しない)。 */
    private function assertNoSnapshots(): void
    {
        if (Schema::hasTable('snapshots') && DB::table('snapshots')->exists()) {
            throw new RuntimeException('snapshots テーブルに行があります(集約のスナップショットは書き換え後の履歴と一致しないため、削除してから実行してください)。');
        }
    }
}
