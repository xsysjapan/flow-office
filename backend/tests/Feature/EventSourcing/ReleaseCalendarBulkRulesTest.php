<?php

namespace Tests\Feature\EventSourcing;

use App\Domain\Attendance\Aggregates\CalendarBulkOperationAggregate;
use App\Domain\Attendance\Commands\ApplyCalendarBulkOperation;
use App\Domain\Attendance\Commands\CreateDefaultWorkStyle;
use App\Domain\Attendance\Commands\RevertCalendarBulkOperation;
use App\Domain\Attendance\Projectors\CalendarBulkOperationProjector;
use App\Domain\EventSourcing\CommandBus;
use App\Domain\EventSourcing\Rebuild\ReleaseMigrator;
use App\Domain\EventSourcing\Rebuild\CalendarBulkOperationTargetIdMigrator;
use App\Domain\EventSourcing\Rebuild\LegacyCalendarBulkOperationTargetIdDetector;
use App\Domain\EventSourcing\Rebuild\ReadModelRebuilder;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\EventSourcing\Concerns\BuildsReadModelRebuildFixtures;
use Tests\TestCase;

/**
 * リリース移行(`events:migrate-release`)の経路で、一括操作の対象行idの決定性・対応表(段2)の規則を確かめるテスト。
 * 単独の移行コマンドは削除済み(docs/changesets/20261204-test-speed-and-migration-cleanup 論点B)。
 * 旧い形式の入力→新しい形式の結果と、補えない・対応が付かない場合に何も変えずに止まることを確かめる。
 */
class ReleaseCalendarBulkRulesTest extends TestCase
{
    private const RELEASE_COMMAND = 'events:migrate-release';

    use BuildsReadModelRebuildFixtures;
    use DatabaseMigrations;

    private const COMMAND = 'events:migrate-release';

    private const TARGETS = 'calendar_bulk_operation_targets';

    private User $admin;

    private User $worker;

    private string $workStyleId;

    public function runDatabaseMigrations()
    {
        $this->runRebuildDatabaseMigrations();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->clearRebuildHeartbeat();
        config(['read_model_rebuild.claim_wait_seconds' => 0]);
        $this->seedAccessControl();

        $this->admin = $this->createEventAdmin();
        $this->worker = $this->createEventUser('Bulk Worker');
        $this->bus()->dispatch(new CreateDefaultWorkStyle([], $this->admin->id));
        $this->workStyleId = (string) DB::table('work_styles')->value('id');
    }

    protected function tearDown(): void
    {
        $this->clearRebuildHeartbeat();
        parent::tearDown();
    }

    private function bus(): CommandBus
    {
        return app(CommandBus::class);
    }

    /** @param  list<string>  $dates */
    private function apply(array $dates, string $policy = 'skip_existing'): string
    {
        $entries = array_map(fn (string $date) => [
            'user_id' => $this->worker->id, 'work_date' => $date, 'work_style_id' => $this->workStyleId, 'schedule_state' => 'WORK',
        ], $dates);

        return $this->bus()->dispatch(new ApplyCalendarBulkOperation(
            'bulk_edit', ['entries' => $entries], $policy, 'テスト', $this->admin->id,
        ))->id;
    }

    private function revert(string $operationId): void
    {
        $this->bus()->dispatch(new RevertCalendarBulkOperation($operationId, $this->admin->id));
    }

    /** @return array<string, string> 対象行のid => 内容(idを除く)のJSON */
    private function liveTargets(): array
    {
        $rows = [];
        foreach (DB::table(self::TARGETS)->orderBy('id')->get() as $row) {
            $row = (array) $row;
            $id = $row['id'];
            unset($row['id'], $row['created_at']);
            $rows[$id] = json_encode($row);
        }

        return $rows;
    }

    /** @return array<int, array<string, mixed>> */
    private function storedEvents(): array
    {
        return DB::table('stored_events')->orderBy('id')->get()->keyBy('id')->map(fn ($row) => (array) $row)->all();
    }

    /** @return list<array<string, mixed>> */
    private function revertedPayloads(string $operationId): array
    {
        return DB::table('stored_events')
            ->where('event_class', 'calendar_bulk_operation.reverted')
            ->where('aggregate_uuid', $operationId)
            ->orderBy('id')->get()
            ->map(fn ($row) => json_decode($row->event_properties, true))
            ->all();
    }

    /**
     * 旧コードの状態にする: 操作の対象行のidをランダムなidへ書き換え、その操作の取消イベントのidも同じランダムなidにする。
     *
     * @return array<string, string> 新id => 旧id
     */
    private function makeLegacy(string $operationId): array
    {
        $old = [];
        foreach (DB::table(self::TARGETS)->where('calendar_bulk_operation_id', $operationId)->orderBy('id')->get() as $row) {
            $legacyId = (string) Str::uuid();
            DB::table(self::TARGETS)->where('id', $row->id)->update(['id' => $legacyId]);
            $old[$row->id] = $legacyId;
        }
        foreach (DB::table('stored_events')->where('event_class', 'calendar_bulk_operation.reverted')->where('aggregate_uuid', $operationId)->get() as $event) {
            $payload = json_decode($event->event_properties, true);
            foreach (['revertedTargetIds', 'excludedTargetIds'] as $key) {
                $payload[$key] = array_map(fn (string $id) => $old[$id], $payload[$key]);
            }
            DB::table('stored_events')->where('id', $event->id)->update(['event_properties' => json_encode($payload)]);
        }

        return $old;
    }

    /** 同じ取消イベントをもう1件、版を進めて追記する(旧コードで二重に取り消された履歴の再現)。 */
    private function duplicateRevertedEvent(string $operationId): void
    {
        $row = (array) DB::table('stored_events')->where('event_class', 'calendar_bulk_operation.reverted')->where('aggregate_uuid', $operationId)->orderBy('id')->first();
        unset($row['id']);
        $row['aggregate_version'] = (int) DB::table('stored_events')->where('aggregate_uuid', $operationId)->max('aggregate_version') + 1;
        DB::table('stored_events')->insert($row);
    }

    /** @return list<string> */
    private function backupTables(): array
    {
        return array_values(array_filter(
            array_column(Schema::getTables(), 'name'),
            fn (string $name) => str_starts_with($name, ReleaseMigrator::BACKUP_PREFIX),
        ));
    }

    private function correctionLogCount(): int
    {
        return DB::table('stored_event_corrections')->where('correction_key', CalendarBulkOperationTargetIdMigrator::CORRECTION_KEY)->count();
    }

    public function test_target_ids_are_deterministic_and_the_rebuild_keeps_them(): void
    {
        $operationId = $this->apply(['2026-12-01', '2026-12-02']);
        $this->revert($operationId);
        $other = $this->apply(['2026-12-03']);

        $ids = DB::table(self::TARGETS)->where('calendar_bulk_operation_id', $operationId)->orderBy('id')->pluck('id')->all();
        $expected = [CalendarBulkOperationProjector::targetId($operationId, 0), CalendarBulkOperationProjector::targetId($operationId, 1)];
        sort($expected);
        $this->assertSame($expected, $ids);
        $this->assertSame(
            [CalendarBulkOperationProjector::targetId($other, 0)],
            DB::table(self::TARGETS)->where('calendar_bulk_operation_id', $other)->pluck('id')->all(),
        );
        $reverted = $this->revertedPayloads($operationId)[0]['revertedTargetIds'];
        $this->assertEqualsCanonicalizing($expected, $reverted);

        $before = $this->liveTargets();
        $dry = app(ReadModelRebuilder::class)->rebuild(true);
        $this->assertSame(0, $dry['changed_tables'], '一括操作の適用と取消の後に、試し実行の差分が0');

        app(ReadModelRebuilder::class)->rebuild(false);
        $this->assertSame($before, $this->liveTargets(), '作り直しの前後で対象行のidと内容が同じ');
        $this->assertSame(0, (new LegacyCalendarBulkOperationTargetIdDetector)->count());
    }

    public function test_it_stops_without_changing_anything_when_an_id_cannot_be_mapped(): void
    {
        $operationId = $this->apply(['2026-12-01', '2026-12-02']);
        $this->revert($operationId);
        $old = $this->makeLegacy($operationId);
        // ライブの対象行が1行無い(対応が付かないidができる)。
        $missing = array_values($old)[0];
        DB::table(self::TARGETS)->where('id', $missing)->delete();
        $events = $this->storedEvents();
        $live = $this->liveTargets();

        $this->artisan(self::RELEASE_COMMAND)
            ->assertExitCode(1);

        $this->artisan(self::RELEASE_COMMAND, ['--execute' => true])->assertExitCode(1);

        $this->assertSame($events, $this->storedEvents());
        $this->assertSame($live, $this->liveTargets());
        $this->assertSame([], $this->backupTables());
        $this->assertSame(0, $this->correctionLogCount());
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_targets_with_the_same_key_are_paired_one_to_one(): void
    {
        // 適用イベントの要素のキー(利用者・日付・予定行のid・結果・error_code・previous_snapshot)が同じ2件(と、別の1件)を直接記録する。
        $operationId = (string) Str::uuid();
        $target = ['user_id' => $this->worker->id, 'work_date' => '2026-12-01', 'employee_calendar_entry_id' => null, 'result' => 'applied', 'error_code' => null, 'previous_snapshot' => ['b' => 1, 'a' => ['y' => 2, 'x' => 1]]];
        $this->insertEvent($operationId, 1, 'calendar_bulk_operation.applied', [
            'operationType' => 'bulk_edit', 'targetScope' => ['entries' => []], 'conflictPolicy' => 'overwrite', 'reason' => 'テスト',
            'targets' => [$target, $target, ['work_date' => '2026-12-02'] + $target], 'requestedByUserId' => $this->admin->id,
        ]);
        app(ReadModelRebuilder::class)->rebuild(false);
        $new = [0, 1, 2];
        $newIds = array_map(fn (int $i) => CalendarBulkOperationProjector::targetId($operationId, $i), $new);
        $this->assertEqualsCanonicalizing($newIds, DB::table(self::TARGETS)->pluck('id')->all());
        $this->insertEvent($operationId, 2, 'calendar_bulk_operation.reverted', [
            'revertedTargetIds' => $newIds, 'excludedTargetIds' => [], 'revertedByUserId' => $this->admin->id,
        ]);
        // 直接入れた取消イベントをライブに反映してから旧形式にする(リリース移行の検証は、許可外の表の変化を拒否する)。
        app(ReadModelRebuilder::class)->rebuild(false);
        $old = $this->makeLegacy($operationId);
        $this->assertCount(3, $old);

        $this->artisan(self::RELEASE_COMMAND, ['--execute' => true])->assertExitCode(0);

        $this->assertEqualsCanonicalizing($newIds, $this->revertedPayloads($operationId)[0]['revertedTargetIds']);
        $this->assertEqualsCanonicalizing($newIds, DB::table(self::TARGETS)->pluck('id')->all());
        // 日付が違う1件は、必ず位置2の行に対応する。
        $this->assertSame('2026-12-02', substr((string) DB::table(self::TARGETS)->where('id', $newIds[2])->value('work_date'), 0, 10));
    }

    /** @param  array<string, mixed>  $properties */
    private function insertEvent(string $aggregateUuid, int $version, string $class, array $properties): void
    {
        DB::table('stored_events')->insert([
            'aggregate_uuid' => $aggregateUuid, 'aggregate_version' => $version, 'event_version' => 1, 'event_class' => $class,
            'event_properties' => json_encode($properties), 'meta_data' => json_encode(['aggregate-root-uuid' => $aggregateUuid]), 'created_at' => now(),
        ]);
    }

    public function test_double_reverted_events_are_all_rewritten_and_kept(): void
    {
        $operationId = $this->apply(['2026-12-01', '2026-12-02']);
        $this->revert($operationId);
        $this->duplicateRevertedEvent($operationId);
        $this->makeLegacy($operationId);
        $count = DB::table('stored_events')->count();
        $this->assertSame(2, (new \ReflectionClass(LegacyCalendarBulkOperationTargetIdDetector::class))->newInstance()->count());

        $this->artisan(self::RELEASE_COMMAND, ['--execute' => true])->assertExitCode(0);

        $this->assertSame($count, DB::table('stored_events')->count(), 'イベントは消さない');
        $payloads = $this->revertedPayloads($operationId);
        $this->assertCount(2, $payloads);
        $expected = [CalendarBulkOperationProjector::targetId($operationId, 0), CalendarBulkOperationProjector::targetId($operationId, 1)];
        foreach ($payloads as $payload) {
            $this->assertEqualsCanonicalizing($expected, $payload['revertedTargetIds']);
        }
        $this->assertSame(2, $this->correctionLogCount());
        // 二重取消の履歴を集約に再構成しても例外にならない。
        $this->assertInstanceOf(CalendarBulkOperationAggregate::class, CalendarBulkOperationAggregate::retrieve($operationId));
    }
}
