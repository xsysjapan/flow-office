<?php

namespace Tests\Feature\EventSourcing;

use App\Domain\EventSourcing\Rebuild\GrantRuleBackfillPlanner;
use App\Domain\EventSourcing\Rebuild\ReadModelRebuilder;
use App\Domain\EventSourcing\CommandBus;
use App\Domain\SpecialLeave\Commands\CreateSpecialLeaveGrantRule;
use App\Domain\EventSourcing\Rebuild\SpecialLeaveTypeBackfillMigrator;
use App\Domain\EventSourcing\Rebuild\SpecialLeaveTypeBackfillPlanner;
use App\Domain\EventSourcing\Rebuild\SpecialLeaveTypeIds;
use App\Models\SpecialLeaveType;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Spatie\EventSourcing\Enums\MetaData;
use Tests\Feature\EventSourcing\Concerns\BuildsReadModelRebuildFixtures;
use Tests\Support\CreatesSpecialLeaveTypes;
use Tests\TestCase;

/**
 * 特別休暇の種別の移行(`events:backfill-special-leave-types`)のシナリオテスト(変更セット 20261129-special-leave-type-events 論点3)。
 *
 * 旧形式(イベントの無い種別の行・数字の種別IDのイベント)を直接入れてから、試し実行・本実行・作り直し・2回目・
 * 参照の中止・検証の失敗・作り直しの拒否・付与ルールの移行との組み合わせ(どちらが先でも同じ最終状態)を確かめる。
 */
class SpecialLeaveTypeBackfillCommandTest extends TestCase
{
    use CreatesSpecialLeaveTypes;

    use BuildsReadModelRebuildFixtures;
    use DatabaseMigrations;

    private const COMMAND = 'events:backfill-special-leave-types';

    private const GRANT_COMMAND = 'events:backfill-grant-rules';

    private const RULE_AT = '2026-02-01 09:00:00';

    private const ROW_AT = '2026-03-01 09:00:00';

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
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        $this->clearRebuildHeartbeat();
        parent::tearDown();
    }

    /**
     * 旧形式の種別の行2件(旧ID '1','2')と、旧い整数の種別IDを持つ付与ルールの作成のイベント(時刻は行より前)を入れる。
     */
    private function makeLegacyTypes(): void
    {
        Carbon::setTestNow(self::ROW_AT);
        $this->insertLegacySpecialLeaveTypeRow(['name' => '慶弔休暇', 'is_active' => true, 'requires_grant' => true], '1');
        $this->insertLegacySpecialLeaveTypeRow(['name' => '誕生日休暇', 'is_active' => false, 'requires_grant' => false], '2');
        Carbon::setTestNow();

        $this->insertRuleEvent(specialLeaveTypeId: 1, at: self::RULE_AT);
    }

    /**
     * 特別休暇の付与ルールの作成のイベントを、Commandで作ってから、種別IDだけを旧い整数に書き戻す(読み取りモデルは作成時の値のまま整合する)。
     * 種別の行が無いと作れないので、呼ぶ前に種別の行を入れておく。
     */
    private function insertRuleEvent(mixed $specialLeaveTypeId, string $at): string
    {
        Carbon::setTestNow($at);
        $rule = app(CommandBus::class)->dispatch(new CreateSpecialLeaveGrantRule(
            specialLeaveTypeId: (string) $specialLeaveTypeId, name: '旧い付与ルール', workStyleId: null,
            minAttendanceRate: 80, firstGrantAfterMonths: 0, grantCycleMonths: 12, expiresAfterMonths: null,
            isActive: true, steps: [['continuous_service_months' => 0, 'grant_days' => 1]], actorUserId: null,
        ));
        Carbon::setTestNow();

        $event = DB::table('stored_events')->where('aggregate_uuid', $rule->id)->where('event_class', 'special_leave_grant_rule.created')->first();
        $payload = json_decode((string) $event->event_properties, true);
        $payload['specialLeaveTypeId'] = $specialLeaveTypeId;
        DB::table('stored_events')->where('id', $event->id)->update(['event_properties' => json_encode($payload, JSON_THROW_ON_ERROR)]);

        return (string) $rule->id;
    }

    /** @return array<string, mixed> 種別の表(ID順)。作成・更新の日時は比べない(発生時刻に依る)。 */
    private function typesSnapshot(): array
    {
        return DB::table('special_leave_types')->orderBy('id')->get(['id', 'name', 'is_active', 'requires_grant'])
            ->map(fn ($row) => (array) $row)->all();
    }

    /** @return list<array<string, mixed>> */
    private function storedEvents(): array
    {
        return DB::table('stored_events')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    }

    /** @return list<string> */
    private function backupTables(): array
    {
        return array_values(array_filter(
            array_column(Schema::getTables(), 'name'),
            fn (string $name) => str_starts_with($name, SpecialLeaveTypeBackfillMigrator::BACKUP_PREFIX),
        ));
    }

    public function test_dry_run_is_the_default_and_changes_nothing_but_shows_the_mapping(): void
    {
        $this->makeLegacyTypes();
        $events = $this->storedEvents();
        $types = $this->typesSnapshot();

        $this->artisan(self::COMMAND)
            ->expectsOutputToContain('試し実行(データは変更していません')
            ->assertExitCode(0);

        $this->assertSame($events, $this->storedEvents());
        $this->assertSame($types, $this->typesSnapshot(), '旧い行は残る');
        $this->assertSame([], $this->backupTables());
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_execute_creates_the_created_events_and_rewrites_the_references_to_uuids(): void
    {
        $this->makeLegacyTypes();
        $ruleId = DB::table('stored_events')->where('event_class', 'special_leave_grant_rule.created')->value('aggregate_uuid');

        $this->artisan(self::COMMAND, ['--execute' => true])->assertExitCode(0);

        $first = SpecialLeaveTypeIds::uuid5('1');
        $second = SpecialLeaveTypeIds::uuid5('2');
        $this->assertSame([
            ['id' => $first, 'name' => '慶弔休暇', 'is_active' => 1, 'requires_grant' => 1],
            ['id' => $second, 'name' => '誕生日休暇', 'is_active' => 0, 'requires_grant' => 0],
        ], array_map(fn (array $row) => ['id' => $row['id'], 'name' => $row['name'], 'is_active' => (int) $row['is_active'], 'requires_grant' => (int) $row['requires_grant']], $this->typesSnapshot()));

        // 作成のイベント: 発生時刻は min(行の作成日時, 参照する最古のイベント)。参照は行より前なので、参照の時刻。
        $created = DB::table('stored_events')->where('event_class', 'special_leave_type.created')->orderBy('id')->get();
        $this->assertSame([$first, $second], $created->pluck('aggregate_uuid')->all());
        $this->assertSame(self::RULE_AT, (string) $created[0]->created_at);
        $this->assertSame(self::ROW_AT, (string) $created[1]->created_at);
        $this->assertSame('慶弔休暇', json_decode((string) $created[0]->event_properties, true)['name']);

        // 数字の参照は uuid5 に読み替わり、付与ルールの表も同じ種別を指す。
        $payload = json_decode((string) DB::table('stored_events')->where('aggregate_uuid', $ruleId)->value('event_properties'), true);
        $this->assertSame($first, $payload['specialLeaveTypeId']);
        $this->assertSame($first, DB::table('special_leave_grant_rules')->where('id', $ruleId)->value('special_leave_type_id'));
        $this->assertSame([], DB::table('special_leave_types')->where('id', '1')->get()->all(), '旧い連番の行は残らない');
        $this->assertSame(0, (new \App\Domain\EventSourcing\Rebuild\LegacySpecialLeaveTypeDetector)->count());
        $this->assertCount(1, $this->backupTables());
    }

    public function test_running_again_changes_nothing_and_a_rebuild_keeps_the_same_types(): void
    {
        $this->makeLegacyTypes();
        $this->artisan(self::COMMAND, ['--execute' => true])->assertExitCode(0);
        $events = $this->storedEvents();
        $types = $this->typesSnapshot();
        $backups = $this->backupTables();

        $this->artisan(self::COMMAND, ['--execute' => true])->expectsOutputToContain('対象なし')->assertExitCode(0);
        $this->assertSame($events, $this->storedEvents());
        $this->assertSame($backups, $this->backupTables(), '新しいバックアップ表は作らない');

        $rebuilder = app(ReadModelRebuilder::class);
        $rebuilder->rebuild(false);
        $rebuilder->rebuild(false);
        $this->assertSame($types, $this->typesSnapshot(), '作り直しても同じ内容');
        $this->assertSame($events, $this->storedEvents());
    }

    public function test_the_read_model_rebuild_is_refused_until_the_migration_has_run(): void
    {
        $this->makeLegacyTypes();
        $types = $this->typesSnapshot();

        $this->artisan('read-models:rebuild')->expectsOutputToContain('events:migrate-release')->assertExitCode(1);

        $this->assertThrows(fn () => app(ReadModelRebuilder::class)->rebuild(false), RuntimeException::class, 'events:migrate-release');
        $this->assertSame($types, $this->typesSnapshot(), '拒否したので行は消えていない');
    }

    /** 削除の補正ログ(削除済みの番号)があると、番号を振り直す前に止まり、何も変えない。 */
    public function test_a_delete_correction_log_stops_the_migration_before_anything_changes(): void
    {
        $this->makeLegacyTypes();
        DB::table('stored_event_corrections')->insert([
            'correction_key' => 'test-delete', 'stored_event_id' => 999, 'operation' => 'delete',
            'aggregate_uuid' => null, 'aggregate_version' => null, 'event_class' => 'special_leave_grant_rule.created',
            'before_event_properties' => '{}', 'after_event_properties' => null, 'backup_table' => 'none', 'applied_at' => now(),
        ]);
        $events = $this->storedEvents();
        $types = $this->typesSnapshot();

        $this->artisan(self::COMMAND, ['--execute' => true])->expectsOutputToContain('削除の補正ログがあるため中止します(件数: 1)')->assertExitCode(1);

        $this->assertSame($events, $this->storedEvents());
        $this->assertSame($types, $this->typesSnapshot());
        $this->assertSame([], $this->backupTables());
    }

    public function test_an_orphan_reference_stops_the_migration_and_rolls_back(): void
    {
        $this->makeLegacyTypes();
        // 対応表に無い種別(9)を参照するイベントは、種別の行が無いので、イベントの行を直接入れる(移行は作り直しの前に止まる)。
        DB::table('stored_events')->insert([
            'aggregate_uuid' => (string) Str::uuid(), 'aggregate_version' => 1, 'event_version' => 1,
            'event_class' => 'special_leave_grant_rule.created',
            'event_properties' => json_encode(['specialLeaveTypeId' => 9, 'name' => '孤児', 'workStyleId' => null, 'minAttendanceRate' => 80, 'firstGrantAfterMonths' => 0, 'grantCycleMonths' => 12, 'expiresAfterMonths' => null, 'isActive' => true, 'steps' => [], 'actorUserId' => null], JSON_THROW_ON_ERROR),
            'meta_data' => json_encode([], JSON_THROW_ON_ERROR), 'created_at' => self::ROW_AT,
        ]);
        $events = $this->storedEvents();
        $types = $this->typesSnapshot();

        $this->artisan(self::COMMAND, ['--execute' => true])
            ->expectsOutputToContain('対応表に無い種別ID')
            ->assertExitCode(1);

        $this->assertSame($events, $this->storedEvents());
        $this->assertSame($types, $this->typesSnapshot());
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_everything_is_rolled_back_when_the_result_does_not_match_the_legacy_content(): void
    {
        $this->makeLegacyTypes();
        // 移行の後の表の期待値を、旧い行と違うものにする(検証で不一致になる)。
        $this->app->instance(SpecialLeaveTypeBackfillPlanner::class, new class extends SpecialLeaveTypeBackfillPlanner
        {
            public function plan(array $preserved = []): array
            {
                $plan = parent::plan($preserved);
                $plan['expected']['special_leave_types'] = ['改ざんした期待値'];

                return $plan;
            }
        });
        $events = $this->storedEvents();
        $types = $this->typesSnapshot();

        $this->artisan(self::COMMAND, ['--execute' => true])
            ->expectsOutputToContain('検証に失敗')
            ->assertExitCode(1);

        $this->assertSame($events, $this->storedEvents(), '書き換えは全て戻る');
        $this->assertSame($types, $this->typesSnapshot());
        $this->assertCount(1, $this->backupTables(), 'バックアップ表は残る');
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_a_pending_grant_rule_is_kept_while_the_types_are_migrated_and_the_grant_migration_then_follows(): void
    {
        $this->makeLegacyTypes();
        $this->insertLegacyGrantRule('7', '1');

        $this->artisan(self::COMMAND, ['--execute' => true])
            ->expectsOutputToContain('special_leave_grant_rules')
            ->assertExitCode(0);

        // 付与ルールは作り直さず保持する(旧い行は残り、旧い整数の種別IDのまま)。
        $this->assertSame('1', (string) DB::table('special_leave_grant_rules')->where('id', '7')->value('special_leave_type_id'));
        // 同じ表の作成のイベントの付与ルールも、保持されるので旧い種別IDのまま(表は作り直さない)。
        $this->assertSame(['1', '1'], DB::table('special_leave_grant_rules')->pluck('special_leave_type_id')->map(fn ($id) => (string) $id)->sort()->values()->all());

        $this->artisan(self::GRANT_COMMAND, ['--execute' => true])->assertExitCode(0);

        $this->assertFinalState();
    }

    public function test_the_final_state_is_the_same_when_the_grant_migration_runs_first(): void
    {
        $this->makeLegacyTypes();
        $this->insertLegacyGrantRule('7', '1');

        $this->artisan(self::GRANT_COMMAND, ['--execute' => true])->assertExitCode(0);
        $this->artisan(self::COMMAND, ['--execute' => true])->assertExitCode(0);

        $this->assertFinalState();
    }

    public function test_the_final_state_is_the_same_when_the_type_migration_runs_first(): void
    {
        $this->makeLegacyTypes();
        $this->insertLegacyGrantRule('7', '1');

        $this->artisan(self::COMMAND, ['--execute' => true])->assertExitCode(0);
        $this->artisan(self::GRANT_COMMAND, ['--execute' => true])->assertExitCode(0);

        $this->assertFinalState();
    }

    /** 両方の順序の最終状態(同じであること)。 */
    private function assertFinalState(): void
    {
        $first = SpecialLeaveTypeIds::uuid5('1');
        $second = SpecialLeaveTypeIds::uuid5('2');
        $this->assertSame([$first, $second], DB::table('special_leave_types')->orderBy('id')->pluck('id')->all());
        $this->assertSame('慶弔休暇', SpecialLeaveType::query()->findOrFail($first)->name);
        $this->assertSame(0, DB::table('special_leave_types')->where('id', '1')->count());

        $ruleId = GrantRuleBackfillPlanner::specialRuleId('7');
        $this->assertSame($first, DB::table('special_leave_grant_rules')->where('id', $ruleId)->value('special_leave_type_id'));
        $this->assertSame(0, DB::table('special_leave_grant_rules')->where('id', '7')->count(), '旧い行は残らない');
        // 作り直しで作った付与ルール(作成のイベントあり)と、移行した付与ルールの両方が、移行後の種別を指す。
        $this->assertSame(0, DB::table('special_leave_grant_rules')->where('special_leave_type_id', '!=', $first)->count());
        $this->assertSame(2, DB::table('special_leave_grant_rules')->count());

        $this->assertSame($first, json_decode((string) DB::table('stored_events')->where('aggregate_uuid', $ruleId)->value('event_properties'), true)['specialLeaveTypeId']);
        $this->assertSame(0, DB::table('stored_events')->where('event_class', 'special_leave_grant_rule.created')->where('event_properties', 'like', '%"specialLeaveTypeId":1,%')->count());
    }

    private function insertLegacyGrantRule(string $id, string $typeId): void
    {
        DB::table('special_leave_grant_rules')->insert([
            'id' => $id, 'special_leave_type_id' => $typeId, 'work_style_id' => null, 'name' => '旧い行の付与ルール',
            'min_attendance_rate' => 80, 'first_grant_after_months' => 0, 'grant_cycle_months' => 12,
            'expires_after_months' => null, 'is_active' => true, 'created_at' => self::ROW_AT, 'updated_at' => self::ROW_AT,
        ]);
        DB::table('special_leave_grant_rule_steps')->insert([
            'rule_id' => $id, 'continuous_service_months' => 0, 'grant_days' => 1, 'created_at' => self::ROW_AT, 'updated_at' => self::ROW_AT,
        ]);
    }
}
