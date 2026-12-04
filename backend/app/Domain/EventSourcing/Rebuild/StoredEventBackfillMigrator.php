<?php

namespace App\Domain\EventSourcing\Rebuild;

use App\Domain\Attendance\Events\HolidayCalendarSourceSyncReverted;
use App\Domain\EventSourcing\Correction\StoredEventRewrite;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Spatie\EventSourcing\Enums\MetaData;

/**
 * `stored_events` を書き換える移行(旧形式の行にイベントを作る・payloadの種別IDを読み替える)の共通の基底クラス
 * (変更セット 20261129-special-leave-type-events 論点3の補足。付与ルール・Drafted・特別休暇の種別の3つの移行で共通)。
 *
 * 共通: バックアップ表(移行の前の複写。`backupPrefix()`で名前を決める)・snapshots の拒否・番号の振り直し(新しいイベントを
 * 発生時刻の位置に入れ、既存の行の id・meta_data の参照・補正ログの stored_event_id を付け替える)。
 * 子は `remapPayload()` を上書きして、payload の書き換えを足す(既定は、取消のイベントの取り消す元の番号の付け替え)。
 *
 * トランザクションの中ではDDL・TRUNCATEを発行しない(MySQLの暗黙コミット)。
 */
abstract class StoredEventBackfillMigrator
{
    protected const CHUNK = 500;

    protected ?string $backupTable = null;

    public function __construct(
        protected readonly ReadModelRebuilder $rebuilder,
        protected readonly EventStoreRebuildWriter $writer,
    ) {}

    /** バックアップ表の名前の接頭辞(例: `stored_events_backup_grantrules_`)。 */
    abstract protected function backupPrefix(): string;

    /** リリース移行の統括役が、補正ログに書くバックアップ表の名前を渡す(試し実行では '(試し実行)')。 */
    public function useBackupTable(string $name): void
    {
        $this->backupTable = $name;
    }

    /** 直近の migrate() で作ったバックアップ表の名前(作っていなければnull)。 */
    public function backupTable(): ?string
    {
        return $this->backupTable;
    }

    /**
     * トランザクションの中で、stored_events の番号を振り直し、新しいイベントを入れる。
     *
     * @param  list<array<string, mixed>>  $events  書く新しいイベント(発生順。created_at・aggregate_uuid・aggregate_version・event_class・event_properties・meta)
     */
    protected function rewriteStoredEvents(array $events, float $startedAt, int $limitSeconds): void
    {
        $oldRows = [];
        DB::table('stored_events')->orderBy('id')->chunkById(self::CHUNK, function ($chunk) use (&$oldRows): void {
            foreach ($chunk as $row) {
                $oldRows[] = ['id' => (int) $row->id, 'created_at' => CarbonImmutable::parse((string) $row->created_at)->format('Y-m-d H:i:s')];
            }
            ReadModelRebuilder::heartbeat();
        });

        $placed = GrantRuleBackfillPlanner::place($oldRows, array_column($events, 'created_at'));
        $maxId = $oldRows === [] ? 0 : max(array_column($oldRows, 'id'));
        // 既存の行を、新しい番号(1〜total)と重ならない範囲へ一度ずらす。
        $shift = $maxId + $placed['total'] + 1;
        DB::table('stored_events')->update([...StoredEventTimestampColumns::keepCurrent('stored_events'), 'id' => DB::raw('id + '.$shift)]);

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
                DB::table('stored_events')->where('id', $row->id)->update([...$update, ...StoredEventTimestampColumns::keepCurrent('stored_events')]);
            }
            ReadModelRebuilder::heartbeat();
            $this->rebuilder->assertWithinTimeLimit($startedAt, $limitSeconds);
        }

        foreach ($events as $i => $event) {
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
     * リリース移行の統括役から呼ぶ: 複数の移行の新しいイベントを、番号の振り直し1回でまとめて書く(`events` は発生順に並べたもの)。
     * 子(`remapPayload`)が持つ書き換え(種別IDの読み替え等)も同じ1回で行う。
     *
     * @param  list<array<string, mixed>>  $events
     */
    public function renumber(array $events, float $startedAt, int $limitSeconds): void
    {
        $this->rewriteStoredEvents($events, $startedAt, $limitSeconds);
    }

    /**
     * イベント本体(payload)の中の stored_events の番号を新しい番号へ付け替える。変わらなければ null。
     *
     * 対象: 取消のイベントの取り消す元のイベント(`HolidayCalendarSourceSyncReverted::revertedStoredEventId`)。
     * 2026-11-29時点で、payloadに stored_events の番号を持つイベントは、この1種類だけ(`grep -rn 'StoredEventId\|source_event_id'`で確認)。増えたらここを足す。
     *
     * @param  array<int, int>  $targets
     */
    protected function remapPayload(string $eventClass, string $json, array $targets): ?string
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
    protected function remapMeta(array $meta, array $targets, int $target): array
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
    protected function remapCorrectionLog(array $targets, int $shift): void
    {
        if (! Schema::hasTable('stored_event_corrections')) {
            return;
        }

        $rows = DB::table('stored_event_corrections')->get(['id', 'stored_event_id'])
            ->filter(fn ($row) => isset($targets[(int) $row->stored_event_id]))
            ->values();
        foreach ($rows as $row) {
            DB::table('stored_event_corrections')->where('id', $row->id)->update(['stored_event_id' => (int) $row->stored_event_id + $shift, ...StoredEventTimestampColumns::keepCurrent('stored_event_corrections')]);
        }
        foreach ($rows as $row) {
            DB::table('stored_event_corrections')->where('id', $row->id)->update(['stored_event_id' => $targets[(int) $row->stored_event_id], ...StoredEventTimestampColumns::keepCurrent('stored_event_corrections')]);
        }
    }

    /**
     * トランザクションの前に、stored_events の複写(主キー・索引つき)を作る。既にあれば失敗する。
     *
     * @param  string|null  $eventClass  指定すれば、そのイベントの種類の行だけを複写する(移行が書き換える行だけのバックアップ)
     */
    protected function createBackup(?string $eventClass = null): void
    {
        $backup = $this->backupPrefix().now()->format('YmdHis');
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

        $columns = ['id', 'aggregate_uuid', 'aggregate_version', 'event_version', 'event_class', 'event_properties', 'meta_data', 'created_at'];
        DB::table($backup)->insertUsing(
            $columns,
            DB::table('stored_events')->select($columns)->when($eventClass !== null, fn ($query) => $query->where('event_class', $eventClass)),
        );
    }

    /**
     * 削除の補正ログ(operation=delete。削除済みの番号を指す)があれば止める。番号を振り直すと、削除済みの番号が
     * 別のイベント(振り直し後に同じ番号になった行)を指してしまい、補正ログの意味が壊れるため。
     * migrate() の最初(バックアップ表を作る前)に呼ぶ。何も変えずに止める。
     */
    public function assertNoDeleteCorrections(): void
    {
        if (! Schema::hasTable('stored_event_corrections')) {
            return;
        }

        $count = DB::table('stored_event_corrections')->where('operation', StoredEventRewrite::DELETE)->count();
        if ($count > 0) {
            throw new RuntimeException("削除の補正ログがあるため中止します(件数: {$count})。削除済みの番号は振り直し後に別のイベントを指すため、番号を振り直す移行は実行できません。何も変更していません。");
        }
    }

    /** snapshots に行があれば止める(集約のスナップショットは書き換え後の履歴と一致しない)。 */
    public function assertNoSnapshots(): void
    {
        if (Schema::hasTable('snapshots') && DB::table('snapshots')->exists()) {
            throw new RuntimeException('snapshots テーブルに行があります(集約のスナップショットは書き換え後の履歴と一致しないため、削除してから実行してください)。');
        }
    }
}
