<?php

namespace App\Domain\EventSourcing\Rebuild;

use App\Domain\EventSourcing\Correction\StoredEventCorrector;
use App\Domain\EventSourcing\Correction\StoredEventRewrite;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * 過去の取消イベント(calendar_bulk_operation.reverted)の`revertedTargetIds`・`excludedTargetIds`を、新しいidへ書き換える段の口
 * (リリース移行の段(2)。docs/changesets/20261123-rebuild-drift-fixes/spec.md 論点3)。
 *
 * 試し実行・本実行・バックアップ・作り直し・検証の手順は、統括役(`ReleaseMigrator`・`events:migrate-release`)が1つのトランザクションで行う。
 * 単独の移行コマンドは削除済み(docs/changesets/20261204-test-speed-and-migration-cleanup 論点B)。
 * 検証(合格条件)の本体は `verify` にある(作り直した後の対象行・対応表・取消イベントのid)。
 */
final class CalendarBulkOperationTargetIdMigrator
{
    public const CORRECTION_KEY = 'calendar_bulk_operation_target_ids';

    public const TARGET_TABLE = 'calendar_bulk_operation_targets';

    private ?string $backupTable = null;

    public function __construct(
        private readonly CalendarBulkOperationTargetIdPlanner $planner,
    ) {}

    /** リリース移行の統括役が、補正ログに書くバックアップ表の名前を渡す(試し実行では '(試し実行)')。 */
    public function useBackupTable(string $name): void
    {
        $this->backupTable = $name;
    }

    /**
     * 補正の計画を作る(読み取りのみ)。
     *
     * @return array{events: list<array<string, mixed>>, mapping: array<string, array<string, string>>, unmapped: list<array<string, mixed>>}
     */
    public function plan(): array
    {
        $plan = $this->planner->plan();
        ReadModelRebuilder::heartbeat();

        return $plan;
    }

    /**
     * 対応が付かないidがあれば止める。
     *
     * @param  array{unmapped: list<array<string, mixed>>}  $plan
     */
    public function assertExecutable(array $plan): void
    {
        if ($plan['unmapped'] !== []) {
            throw new RuntimeException($this->unmappedMessage($plan['unmapped']));
        }
    }

    /**
     * 計画のイベントをすべて書き換える(補正ログも書く。トランザクションの中で呼ぶ)。
     *
     * @param  array{events: list<array<string, mixed>>}  $plan
     */
    public function rewriteAll(array $plan): void
    {
        foreach ($plan['events'] as $event) {
            $this->rewrite($event);
        }
        ReadModelRebuilder::heartbeat();
    }

    /**
     * 現在の対象行を id => (id を除く列の正規化した値) で返す(書き換え前・作り直し後の比較用)。
     *
     * @return array<string, array<string, string>>
     */
    public function captureRows(): array
    {
        return $this->rowsById(new ReadModelFingerprinter);
    }

    /** @param  array{id: int, aggregate_uuid: string, aggregate_version: ?int, event_class: string, raw: string, before: array<string, mixed>, after: array<string, mixed>|null}  $event */
    private function rewrite(array $event): void
    {
        $current = DB::table('stored_events')->where('id', $event['id'])->lockForUpdate()->first();
        if ($current === null || (string) $current->event_properties !== $event['raw']) {
            throw new RuntimeException("stored_events.id={$event['id']} が試し実行の後に変更されました。");
        }

        $afterJson = json_encode($event['after'], JSON_THROW_ON_ERROR);
        DB::table('stored_events')->where('id', $event['id'])->update(['event_properties' => $afterJson, ...StoredEventTimestampColumns::keepCurrent('stored_events')]);
        DB::table(StoredEventCorrector::LOG_TABLE)->insert([
            'correction_key' => self::CORRECTION_KEY,
            'stored_event_id' => $event['id'],
            'operation' => StoredEventRewrite::REWRITE,
            'aggregate_uuid' => $current->aggregate_uuid,
            'aggregate_version' => $current->aggregate_version,
            'event_class' => $current->event_class,
            'before_event_properties' => $current->event_properties,
            'after_event_properties' => $afterJson,
            'backup_table' => $this->backupTable,
            'applied_at' => now(),
        ]);
    }

    /**
     * 検証(合格条件1〜3)。
     *
     * @param  array{events: list<array<string, mixed>>, mapping: array<string, array<string, string>>, unmapped: list<array<string, mixed>>}  $plan
     * @param  array<string, array<string, string>>  $before  書き換え前のライブの対象行(id => idを除く列)
     * @param  array<string, array<string, string>>  $after  作り直した後の対象行
     */
    public function verify(array $plan, array $before, array $after): void
    {
        $signatures = fn (array $rows): array => array_count_values(array_map(
            fn (array $row) => json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            array_values($rows),
        ));
        $beforeSignatures = $signatures($before);
        $afterSignatures = $signatures($after);
        ksort($beforeSignatures);
        ksort($afterSignatures);
        if ($beforeSignatures !== $afterSignatures) {
            throw new RuntimeException('検証に失敗しました: 作り直した後の対象行が、書き換え前のライブの対象行とid以外の列で一致しません'
                .'(前 '.count($before).' 行・後 '.count($after).' 行)。');
        }

        foreach ($plan['mapping'] as $pairs) {
            foreach ($pairs as $old => $new) {
                if (! isset($before[$old], $after[$new]) || $before[$old] !== $after[$new]) {
                    throw new RuntimeException("検証に失敗しました: 対応表の {$old} -> {$new} の行が一致しません。");
                }
            }
        }

        foreach ($plan['events'] as $event) {
            foreach ($this->idsOf((array) $event['after']) as $id) {
                if (! isset($after[$id])) {
                    throw new RuntimeException("検証に失敗しました: 取消イベント(stored_events.id={$event['id']})のid {$id} が、作り直した対象行にありません。");
                }
            }
        }
    }

    /**
     * 対象行を id => (id を除く列の正規化した値) で返す。
     *
     * @return array<string, array<string, string>>
     */
    private function rowsById(ReadModelFingerprinter $fingerprinter): array
    {
        $data = $fingerprinter->normalizedRows(self::TARGET_TABLE);
        if ($data === null) {
            throw new RuntimeException(self::TARGET_TABLE.' が存在しません。');
        }

        $rows = [];
        foreach ($data['rows'] as $row) {
            $id = (string) $row['id'];
            unset($row['id']);
            $rows[$id] = $row;
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $properties
     * @return list<string>
     */
    private function idsOf(array $properties): array
    {
        return array_map('strval', array_merge((array) ($properties['revertedTargetIds'] ?? []), (array) ($properties['excludedTargetIds'] ?? [])));
    }

    /** @param  list<array{event_id: int, operation_id: string, old_id: string}>  $unmapped */
    private function unmappedMessage(array $unmapped): string
    {
        $items = array_map(fn (array $row) => "stored_events.id={$row['event_id']} 操作={$row['operation_id']} id={$row['old_id']}", array_slice($unmapped, 0, 10));

        return '対応が付かないidが'.count($unmapped).'件あります(過去の事実が決められないため、人が確認してください): '
            .implode(' / ', $items).(count($unmapped) > 10 ? ' ほか'.(count($unmapped) - 10).'件' : '');
    }
}
