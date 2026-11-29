<?php

namespace Tests\Feature\EventSourcing;

use App\Domain\EventSourcing\Rebuild\GrantRuleBackfillMigrator;
use App\Domain\Attendance\Aggregates\HolidayCalendarSourceAggregate;
use App\Domain\BackOffice\Aggregates\BackOfficeTaskAggregate;
use App\Domain\EventSourcing\Rebuild\GrantRuleBackfillPlanner;
use App\Domain\EventSourcing\Rebuild\GrantRuleSignatures;
use App\Domain\EventSourcing\Rebuild\LegacyGrantRuleDetector;
use App\Domain\EventSourcing\Rebuild\ReadModelRebuilder;
use App\Domain\PaidLeaveSchedule\Aggregates\PaidLeaveGrantPolicyAggregate;
use App\Domain\PaidLeaveSchedule\Aggregates\PaidLeaveProportionalGrantPolicyAggregate;
use App\Models\PaidLeaveGrantRule;
use App\Models\PaidLeaveGrantRuleStep;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Spatie\EventSourcing\StoredEvents\ShouldBeStored;
use Tests\Feature\EventSourcing\Concerns\BuildsReadModelRebuildFixtures;
use Tests\TestCase;
use Tests\Support\CreatesSpecialLeaveTypes;

/**
 * 旧形式の付与ルール・付与表(親のイベントが無い行)の移行(`events:backfill-grant-rules`)のシナリオテスト
 * (docs/changesets/20261128-grant-rules-events 論点3b)。
 *
 * 旧形式の行は、マイグレーション後の型(文字列のID)で直接入れる(旧い整数のIDの行と同じ見た目。イベントは作らない)。
 * 試し実行・本実行・作り直しの結果・2回目の実行・作り直しの拒否・検証の失敗・スナップショットの拒否・補正ログとメタデータの番号を確かめる。
 */
class GrantRuleBackfillCommandTest extends TestCase
{
    use CreatesSpecialLeaveTypes;

    use BuildsReadModelRebuildFixtures;
    use DatabaseMigrations;

    private const COMMAND = 'events:backfill-grant-rules';

    /** 旧形式の行の数: 有給のルール2・段3・通常の付与表3行(2版)・比例の付与表1行・特別休暇のルール1 */
    private const LEGACY_ROWS = 7;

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
        $this->clearRebuildHeartbeat();
        parent::tearDown();
    }

    /** 旧形式の行を入れる(イベントは作らない)。 */
    private function makeLegacyRows(): void
    {
        $typeId = $this->insertLegacySpecialLeaveTypeRow(['name' => '慶弔休暇']);

        DB::table('paid_leave_grant_rules')->insert([
            ['id' => '1', 'name' => '全社・年度はじめ', 'work_style_id' => null, 'min_attendance_rate' => 80, 'first_grant_after_months' => 6, 'grant_cycle_months' => 12, 'grant_cycle_type' => PaidLeaveGrantRule::CYCLE_TYPE_MASS_GRANT_MONTH, 'is_active' => true, 'created_at' => '2026-04-01 09:00:00', 'updated_at' => '2026-05-01 09:00:00'],
            ['id' => '2', 'name' => '無効のルール', 'work_style_id' => null, 'min_attendance_rate' => 75, 'first_grant_after_months' => 0, 'grant_cycle_months' => 12, 'grant_cycle_type' => PaidLeaveGrantRule::CYCLE_TYPE_ANNIVERSARY, 'is_active' => false, 'created_at' => '2026-04-02 09:00:00', 'updated_at' => '2026-04-02 09:00:00'],
        ]);
        DB::table('paid_leave_grant_rule_steps')->insert([
            ['rule_id' => '1', 'grant_category' => PaidLeaveGrantRuleStep::CATEGORY_NORMAL, 'continuous_service_months' => 6, 'grant_days' => 10, 'created_at' => '2026-04-01 09:00:00', 'updated_at' => '2026-04-01 09:00:00'],
            ['rule_id' => '1', 'grant_category' => PaidLeaveGrantRuleStep::CATEGORY_NORMAL, 'continuous_service_months' => 18, 'grant_days' => 11, 'created_at' => '2026-04-01 09:00:00', 'updated_at' => '2026-04-01 09:00:00'],
            ['rule_id' => '2', 'grant_category' => PaidLeaveGrantRuleStep::CATEGORY_PROPORTIONAL_4, 'continuous_service_months' => 6, 'grant_days' => 7, 'created_at' => '2026-04-02 09:00:00', 'updated_at' => '2026-04-02 09:00:00'],
        ]);

        DB::table('paid_leave_grant_policies')->insert([
            ['version' => 'v1', 'continuous_service_months' => 6, 'grant_days' => 10.0, 'effective_from' => '2026-04-01', 'is_active' => false, 'created_at' => '2026-04-01 08:00:00', 'updated_at' => '2026-04-01 08:00:00'],
            ['version' => 'v1', 'continuous_service_months' => 18, 'grant_days' => 11.0, 'effective_from' => '2026-04-01', 'is_active' => false, 'created_at' => '2026-04-01 08:00:00', 'updated_at' => '2026-04-01 08:00:00'],
            ['version' => 'v2', 'continuous_service_months' => 6, 'grant_days' => 10.0, 'effective_from' => '2026-06-01', 'is_active' => true, 'created_at' => '2026-06-01 08:00:00', 'updated_at' => '2026-06-01 08:00:00'],
        ]);
        DB::table('paid_leave_proportional_grant_policies')->insert([
            ['version' => 'v1', 'weekly_scheduled_days_category' => '4', 'continuous_service_months' => 6, 'grant_days' => 7.0, 'effective_from' => '2026-04-01', 'is_active' => true, 'created_at' => '2026-04-01 08:00:00', 'updated_at' => '2026-04-01 08:00:00'],
        ]);

        DB::table('special_leave_grant_rules')->insert([
            'id' => '1', 'special_leave_type_id' => $typeId, 'name' => '慶弔の付与', 'work_style_id' => null, 'min_attendance_rate' => 80,
            'first_grant_after_months' => 0, 'grant_cycle_months' => 12, 'expires_after_months' => null, 'is_active' => true,
            'created_at' => '2026-05-01 09:00:00', 'updated_at' => '2026-05-01 09:00:00',
        ]);
        DB::table('special_leave_grant_rule_steps')->insert([
            ['rule_id' => '1', 'continuous_service_months' => 0, 'grant_days' => 1, 'created_at' => '2026-05-01 09:00:00', 'updated_at' => '2026-05-01 09:00:00'],
            ['rule_id' => '1', 'continuous_service_months' => 6, 'grant_days' => 3, 'created_at' => '2026-05-01 09:00:00', 'updated_at' => '2026-05-01 09:00:00'],
        ]);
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
            fn (string $name) => str_starts_with($name, GrantRuleBackfillMigrator::BACKUP_PREFIX),
        ));
    }

    private function legacyCount(): int
    {
        return (new LegacyGrantRuleDetector)->count();
    }

    public function test_the_detector_counts_the_legacy_rows_and_nothing_else(): void
    {
        $this->assertSame(0, $this->legacyCount());

        $this->makeLegacyRows();

        $this->assertSame(['paid_rules' => 2, 'special_rules' => 1, 'policy_rows' => 3, 'proportional_policy_rows' => 1], (new LegacyGrantRuleDetector)->counts());
        $this->assertSame(self::LEGACY_ROWS, $this->legacyCount());
    }

    public function test_dry_run_is_the_default_and_changes_nothing_but_shows_the_mapping(): void
    {
        $this->makeLegacyRows();
        $events = $this->storedEvents();
        $rules = DB::table('paid_leave_grant_rules')->orderBy('id')->get()->all();

        $this->artisan(self::COMMAND)
            ->expectsOutputToContain('試し実行(データは変更していません')
            ->expectsOutputToContain(GrantRuleBackfillPlanner::paidRuleId('1'))
            ->assertExitCode(0);

        $this->assertSame($events, $this->storedEvents());
        $this->assertEquals($rules, DB::table('paid_leave_grant_rules')->orderBy('id')->get()->all());
        $this->assertSame(self::LEGACY_ROWS, $this->legacyCount(), '旧形式の行は残る');
        $this->assertSame([], $this->backupTables());
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_execute_writes_an_event_for_every_legacy_row_and_places_them_by_their_creation_time(): void
    {
        $this->makeLegacyRows();
        $later = $this->createEventUser('Later Worker');
        $laterEventId = (int) DB::table('stored_events')->where('aggregate_uuid', $later->id)->value('id');

        $this->artisan(self::COMMAND, ['--execute' => true])->expectsOutputToContain('イベントを書き')->assertExitCode(0);

        $this->assertSame(0, $this->legacyCount());
        $this->assertCount(1, $this->backupTables(), 'バックアップ表を作る');

        $ruleId = GrantRuleBackfillPlanner::paidRuleId('1');
        $ruleEvent = DB::table('stored_events')->where('aggregate_uuid', $ruleId)->where('event_class', 'paid_leave_grant_rule.created')->first();
        $this->assertNotNull($ruleEvent);
        $this->assertSame('2026-04-01 09:00:00', (string) $ruleEvent->created_at, '作成の時刻は行の作成時刻');
        $this->assertSame(1, (int) $ruleEvent->aggregate_version);
        $this->assertLessThan($laterEventId, (int) $ruleEvent->id, '過去の時刻の行は、後のイベントより前に入る');

        // 新しいイベントは、旧の行より前後に入っても、番号は1から連番。
        $ids = array_map('intval', DB::table('stored_events')->orderBy('id')->pluck('id')->all());
        $this->assertSame(range(1, count($ids)), $ids);

        // 版は発生順に1から連番(版ごとに1件)。
        $policyVersions = DB::table('stored_events')->where('aggregate_uuid', PaidLeaveGrantPolicyAggregate::aggregateId())->orderBy('id')->get();
        $this->assertSame([1, 2], $policyVersions->pluck('aggregate_version')->map(fn ($v) => (int) $v)->all());
        $this->assertSame(['v1', 'v2'], $policyVersions->map(fn ($row) => json_decode($row->event_properties, true)['version'])->all());

        // 作成の時刻・番号はメタデータにも入る(replayで使う)。
        $meta = json_decode((string) $ruleEvent->meta_data, true);
        $this->assertSame((int) $ruleEvent->id, (int) $meta['stored-event-id']);
        $this->assertSame('2026-04-01 09:00:00', $meta['created-at']);
        $this->assertSame($ruleId, $meta['aggregate-root-uuid']);
    }

    public function test_the_tables_keep_the_same_content_under_the_new_ids_and_a_rebuild_is_the_same(): void
    {
        $this->makeLegacyRows();
        $this->artisan(self::COMMAND, ['--execute' => true])->assertExitCode(0);

        $ruleId = GrantRuleBackfillPlanner::paidRuleId('1');
        $rule = DB::table('paid_leave_grant_rules')->where('id', $ruleId)->first();
        $this->assertSame('全社・年度はじめ', $rule->name);
        $this->assertSame(PaidLeaveGrantRule::CYCLE_TYPE_MASS_GRANT_MONTH, $rule->grant_cycle_type);
        $this->assertSame(1, (int) $rule->is_active);
        $this->assertSame('2026-04-01 09:00:00', (string) $rule->created_at);
        $this->assertNull(DB::table('paid_leave_grant_rules')->where('id', '1')->first(), '旧い整数のIDは残らない');
        $this->assertSame(2, DB::table('paid_leave_grant_rule_steps')->where('rule_id', $ruleId)->count());
        $this->assertSame(1, DB::table('paid_leave_grant_rule_steps')->where('rule_id', GrantRuleBackfillPlanner::paidRuleId('2'))->count());

        $this->assertSame(3, DB::table('paid_leave_grant_policies')->count());
        $this->assertSame(2, DB::table('paid_leave_grant_policies')->where('version', 'v1')->count());
        $this->assertSame(1, DB::table('paid_leave_proportional_grant_policies')->count());

        $specialId = GrantRuleBackfillPlanner::specialRuleId('1');
        $this->assertSame('慶弔の付与', DB::table('special_leave_grant_rules')->where('id', $specialId)->value('name'));
        $this->assertSame(2, DB::table('special_leave_grant_rule_steps')->where('rule_id', $specialId)->count());

        // 特別休暇の種別が旧形式のままだと、作り直しは拒否される(種別の移行が済んでから作り直す)。
        $this->artisan('events:backfill-special-leave-types', ['--execute' => true])->assertExitCode(0);

        // 作成日時はイベントの発生時刻(作り直しを2回しても同じ)。特別休暇のルールも含む。
        $rebuilder = app(ReadModelRebuilder::class);
        $rebuilder->rebuild(false);
        $rebuilder->rebuild(false);
        $this->assertSame('2026-04-01 09:00:00', (string) DB::table('paid_leave_grant_rules')->where('id', $ruleId)->value('created_at'));
        $this->assertSame('2026-05-01 09:00:00', (string) DB::table('special_leave_grant_rules')->where('id', $specialId)->value('created_at'));

        // 作り直しても同じ内容(付与ルール・付与表の表に変更は無い)。
        $readModels = $rebuilder->rebuild(true);
        $changed = array_column(array_filter($readModels['tables'], fn (array $row) => $row['changed']), 'table');
        $this->assertSame([], array_values(array_intersect($changed, GrantRuleSignatures::TABLES)));
    }

    public function test_running_again_changes_nothing(): void
    {
        $this->makeLegacyRows();
        $this->artisan(self::COMMAND, ['--execute' => true])->assertExitCode(0);
        $events = $this->storedEvents();
        $backups = $this->backupTables();

        $this->artisan(self::COMMAND, ['--execute' => true])
            ->expectsOutputToContain('対象なし')
            ->assertExitCode(0);

        $this->assertSame($events, $this->storedEvents());
        $this->assertSame($backups, $this->backupTables(), '新しいバックアップ表は作らない');
    }

    public function test_the_read_model_rebuild_is_refused_until_the_migration_has_run(): void
    {
        $this->makeLegacyRows();
        $rules = DB::table('paid_leave_grant_rules')->count();

        $this->artisan('read-models:rebuild')
            ->expectsOutputToContain('events:migrate-release')
            ->assertExitCode(1);

        $this->assertThrows(fn () => app(ReadModelRebuilder::class)->rebuild(false), RuntimeException::class, 'events:migrate-release');
        $this->assertSame($rules, DB::table('paid_leave_grant_rules')->count(), '拒否したので行は消えていない');
    }

    public function test_everything_is_rolled_back_when_the_rebuild_does_not_match_the_legacy_content(): void
    {
        $this->makeLegacyRows();
        // 移行のイベントの内容を、旧い行と違うものにする(検証で不一致になる)。
        $this->app->instance(GrantRuleBackfillPlanner::class, new class extends GrantRuleBackfillPlanner
        {
            protected function paidRuleEvent(object $rule, array $steps, string $ruleId): ShouldBeStored
            {
                $rule->name = '改ざんした名前';

                return parent::paidRuleEvent($rule, $steps, $ruleId);
            }
        });
        $events = $this->storedEvents();
        $rules = DB::table('paid_leave_grant_rules')->orderBy('id')->get()->all();

        $this->artisan(self::COMMAND, ['--execute' => true])
            ->expectsOutputToContain('検証に失敗')
            ->assertExitCode(1);

        $this->assertSame($events, $this->storedEvents(), '書き換えは全て戻る');
        $this->assertEquals($rules, DB::table('paid_leave_grant_rules')->orderBy('id')->get()->all());
        $this->assertSame(self::LEGACY_ROWS, $this->legacyCount());
        $this->assertCount(1, $this->backupTables(), 'バックアップ表は残る');
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_snapshots_make_the_command_refuse(): void
    {
        $this->makeLegacyRows();
        DB::table('snapshots')->insert([
            'aggregate_uuid' => (string) Str::uuid(), 'aggregate_version' => 1, 'state' => '{}', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $events = $this->storedEvents();

        $this->artisan(self::COMMAND, ['--execute' => true])->expectsOutputToContain('snapshots')->assertExitCode(1);

        $this->assertSame($events, $this->storedEvents());
        $this->assertSame([], $this->backupTables());
    }

    /** 削除の補正ログ(削除済みの番号)があると、番号を振り直す前に止まり、何も変えない(試し実行も同じ)。 */
    public function test_a_delete_correction_log_stops_the_migration_before_anything_changes(): void
    {
        $this->makeLegacyRows();
        DB::table('stored_event_corrections')->insert([
            'correction_key' => 'test-delete', 'stored_event_id' => 999, 'operation' => 'delete',
            'aggregate_uuid' => null, 'aggregate_version' => null, 'event_class' => 'user.created_manually',
            'before_event_properties' => '{}', 'after_event_properties' => null, 'backup_table' => 'none', 'applied_at' => now(),
        ]);
        $events = $this->storedEvents();
        $legacy = $this->legacyCount();

        $this->artisan(self::COMMAND)->expectsOutputToContain('削除の補正ログがあるため中止します(件数: 1)')->assertExitCode(1);
        $this->artisan(self::COMMAND, ['--execute' => true])->expectsOutputToContain('削除の補正ログがあるため中止します(件数: 1)')->assertExitCode(1);

        $this->assertSame($events, $this->storedEvents());
        $this->assertSame($legacy, $this->legacyCount());
        $this->assertSame([], $this->backupTables());
    }

    public function test_the_correction_log_and_the_stored_event_ids_in_the_metadata_follow_the_new_numbers(): void
    {
        $this->makeLegacyRows();
        $later = $this->createEventUser('Later Worker');
        $laterEvent = DB::table('stored_events')->where('aggregate_uuid', $later->id)->first();
        DB::table('stored_event_corrections')->insert([
            'correction_key' => 'test-key', 'stored_event_id' => $laterEvent->id, 'operation' => 'rewrite',
            'aggregate_uuid' => $later->id, 'aggregate_version' => 1, 'event_class' => 'user.created_manually',
            'before_event_properties' => '{}', 'after_event_properties' => null, 'backup_table' => 'none', 'applied_at' => now(),
        ]);

        $this->artisan(self::COMMAND, ['--execute' => true])->assertExitCode(0);

        $log = DB::table('stored_event_corrections')->where('correction_key', 'test-key')->first();
        $moved = DB::table('stored_events')->where('id', $log->stored_event_id)->first();
        $this->assertNotNull($moved);
        $this->assertSame($later->id, $moved->aggregate_uuid, '補正ログは同じイベントを指す');
        $this->assertSame('user.created_manually', $moved->event_class);

        foreach (DB::table('stored_events')->get() as $row) {
            $this->assertSame((int) $row->id, (int) json_decode((string) $row->meta_data, true)['stored-event-id'], "id={$row->id}");
        }
    }

    public function test_the_stored_event_ids_in_the_history_and_in_the_reverted_payload_follow_the_new_numbers(): void
    {
        $this->makeLegacyRows();
        // 移行の後に番号が変わる、新しい(発生時刻の遅い)イベント。履歴の元・取消の元として参照する。
        $user = $this->createEventUser('Source Worker');
        $sourceId = (int) DB::table('stored_events')->where('aggregate_uuid', $user->id)->value('id');

        // 履歴の正規化の保存位置: 取消・作成のイベントの meta_data の最上位の 'history-normalization'.'source_event_id'。
        $taskId = (string) Str::uuid();
        BackOfficeTaskAggregate::retrieve($taskId)->create(
            sourceType: 'attendance_month',
            sourceId: 'month-1',
            taskType: 'attendance_month_confirmation',
            title: '月次勤怠確認',
            assignedDepartment: '人事部',
            dueOn: '2026-07-08',
            occurredAt: CarbonImmutable::parse('2026-07-01 09:00:00'),
            metaData: ['history-normalization' => ['source' => 'attendance_month.approved', 'source_event_id' => $sourceId]],
        )->persist();

        // イベント本体(payload)の stored_events の番号: 同期の取消の revertedStoredEventId。
        $revertId = (string) Str::uuid();
        HolidayCalendarSourceAggregate::retrieve($revertId)->revertLastSync([], $sourceId, $user->id)->persist();

        $this->artisan(self::COMMAND, ['--execute' => true])->assertExitCode(0);

        $task = DB::table('stored_events')->where('aggregate_uuid', $taskId)->first();
        $historyId = json_decode((string) $task->meta_data, true)['history-normalization']['source_event_id'];
        $this->assertSame($user->id, DB::table('stored_events')->where('id', $historyId)->value('aggregate_uuid'), '履歴の元は同じイベントを指す');

        $revert = DB::table('stored_events')->where('aggregate_uuid', $revertId)->first();
        $revertedId = json_decode((string) $revert->event_properties, true)['revertedStoredEventId'];
        $this->assertSame($user->id, DB::table('stored_events')->where('id', $revertedId)->value('aggregate_uuid'), '取消の元は同じイベントを指す');
        $this->assertNotSame($sourceId, $revertedId, '番号は変わっている(付け替えが行われた)');
    }

    /** 表の集約に既に版のイベントがある環境では、移行の版は既存の最大の版の次から振る(一意制約 (aggregate_uuid, aggregate_version) と衝突しない)。 */
    public function test_policy_versions_continue_after_the_versions_already_in_the_event_history(): void
    {
        $this->makeLegacyRows();
        $policyId = PaidLeaveGrantPolicyAggregate::aggregateId();
        $proportionalId = PaidLeaveProportionalGrantPolicyAggregate::aggregateId();
        foreach ([[$policyId, 1, 'v-recorded-1'], [$policyId, 2, 'v-recorded-2'], [$proportionalId, 5, 'p-recorded']] as [$aggregate, $version, $name]) {
            DB::table('stored_events')->insert([
                'aggregate_uuid' => $aggregate, 'aggregate_version' => $version, 'event_version' => 1,
                'event_class' => 'paid_leave_grant_policy.version_published',
                'event_properties' => json_encode(['version' => $name, 'effectiveFrom' => '2026-03-01', 'isActive' => false, 'rows' => []], JSON_THROW_ON_ERROR),
                'meta_data' => json_encode([], JSON_THROW_ON_ERROR), 'created_at' => '2026-03-01 09:00:00',
            ]);
        }

        $plan = app(GrantRuleBackfillPlanner::class)->plan();

        $versions = [];
        foreach ($plan['events'] as $event) {
            if (in_array($event['aggregate_uuid'], [$policyId, $proportionalId], true)) {
                $versions[$event['aggregate_uuid']][] = $event['aggregate_version'];
            }
        }
        $this->assertSame([3, 4], $versions[$policyId], '通常の表は既存の2の次から');
        $this->assertSame([6], $versions[$proportionalId], '比例の表は既存の5の次から');

        $this->artisan(self::COMMAND, ['--execute' => true])->assertExitCode(0);

        $recorded = json_decode((string) DB::table('stored_events')->where('aggregate_uuid', $policyId)->where('aggregate_version', 1)->value('event_properties'), true);
        $this->assertSame('v-recorded-1', $recorded['version'], '既存の版は変わらない');
        $this->assertSame(4, (int) DB::table('stored_events')->where('aggregate_uuid', $policyId)->max('aggregate_version'));
    }

    public function test_the_planner_builds_one_creation_event_per_rule_and_one_version_event_per_policy_version(): void
    {
        $this->makeLegacyRows();

        $plan = app(GrantRuleBackfillPlanner::class)->plan();

        $this->assertCount(6, $plan['events'], '有給のルール2・特別休暇のルール1・通常の版2・比例の版1');
        $classes = array_count_values(array_column($plan['events'], 'event_class'));
        ksort($classes);
        $this->assertSame([
            'paid_leave_grant_policy.version_published' => 2,
            'paid_leave_grant_rule.created' => 2,
            'paid_leave_proportional_grant_policy.version_published' => 1,
            'special_leave_grant_rule.created' => 1,
        ], $classes);

        $times = array_column($plan['events'], 'created_at');
        $sorted = $times;
        sort($sorted);
        $this->assertSame($sorted, $times, '発生時刻の順に並ぶ');
        $this->assertContains(GrantRuleBackfillPlanner::paidRuleId('1'), array_column($plan['events'], 'aggregate_uuid'));
    }
}
