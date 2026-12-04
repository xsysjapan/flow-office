<?php

namespace Tests\Feature\EventSourcing;

use App\Domain\AssetNumbering\Commands\ConfigureAssetNumberRule;
use App\Domain\Attendance\Commands\ApplyCalendarBulkOperation;
use App\Domain\Attendance\Commands\CreateDefaultWorkStyle;
use App\Domain\Attendance\Commands\RevertCalendarBulkOperation;
use App\Domain\Attendance\Commands\CreateCompanyCalendar;
use App\Domain\Attendance\Commands\RegisterHolidayCalendarSource;
use App\Domain\Attendance\Commands\SyncHolidayCalendarSource;
use App\Domain\Attendance\Events\HolidayCalendarSourceSynced;
use App\Domain\Device\Commands\RegisterDevice;
use App\Domain\EventSourcing\CommandBus;
use App\Domain\EventSourcing\Rebuild\LegacyBooleanPropertyDetector;
use App\Domain\EventSourcing\Rebuild\LegacyCalendarBulkOperationTargetIdDetector;
use App\Domain\EventSourcing\Rebuild\LegacyGrantRuleDetector;
use App\Domain\EventSourcing\Rebuild\LegacySpecialLeaveTypeDetector;
use App\Domain\EventSourcing\Rebuild\LegacyUserSettingsDetector;
use App\Domain\EventSourcing\Rebuild\LegacyWorkflowDraftedDetector;
use App\Domain\EventSourcing\Rebuild\ReadModelFingerprinter;
use App\Domain\EventSourcing\Rebuild\ReadModelRebuilder;
use App\Domain\EventSourcing\Rebuild\RebuildBlockers;
use App\Domain\EventSourcing\Rebuild\ReleaseMigrator;
use App\Domain\EventSourcing\Rebuild\SpecialLeaveTypeIds;
use App\Domain\Workflow\Commands\DraftWorkflowRequest;
use App\Models\DeviceHeartbeat;
use App\Models\PaidLeaveGrantRule;
use App\Models\PaidLeaveGrantRuleStep;
use App\Models\RequestType;
use App\Models\User;
use App\Services\EventSourcing\CorrectionPendingService;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\EventSourcing\EventHandlers\Projectors\Projector;
use Spatie\EventSourcing\Projectionist;
use Tests\Feature\EventSourcing\Concerns\BuildsReadModelRebuildFixtures;
use Tests\Support\CreatesSpecialLeaveTypes;
use Tests\TestCase;

/**
 * リリース移行の複合シナリオ(docs/changesets/20261129-migration-review-fixes のテスト・原則16)。
 *
 * 本番に近い1つの状態に、6つの検出器の旧形式をすべて同時に入れる(真偽値の項目名・利用者の設定値・一括操作の対象ID・
 * 付与ルールの行(イベント無し)・特別休暇の種別(整数ID)と参照(整数の種別ID)・申請時点の設定が無い起票・祝日同期(dayChanges つき)・
 * 特別休暇の申請の起票(種別IDが整数)・新設の派生表は空)。その状態から、統括役(`events:migrate-release`)の試し実行・本実行・
 * 2回目・作り直しの試し実行・補正待ちの解消・新設の表・ID の不変を確かめる。異常系は、段の失敗の注入・許可外の表・
 * 事前条件・旧7コマンドの拒否で確かめる。
 */
class ReleaseCompositeScenarioTest extends TestCase
{
    use BuildsReadModelRebuildFixtures;
    use CreatesSpecialLeaveTypes;
    use DatabaseMigrations;

    private const COMMAND = 'events:migrate-release';

    private const TARGETS = 'calendar_bulk_operation_targets';

    /** 新設の派生テーブル(リリースで新設し、旧形式の状態では空)。 */
    private const NEW_TABLES = [
        'paid_leave_request_days', 'special_leave_request_days', 'compensatory_leave_request_days',
        'expense_claim_workflow_links', 'shift_swap_workflow_links', 'attendance_month_workflow_links',
        'attendance_confirmation_revert_workflow_links', 'asset_loan_workflow_links', 'backoffice_workflow_task_settings',
    ];

    /** 旧コマンド(管理画面から外した7つ。単独で実行しても、他の保留があれば統括役を案内して拒否する)。 */
    private const OLD_COMMANDS = [
        'events:rename-boolean-properties', 'events:fix-user-settings-at-replay', 'events:fix-calendar-bulk-operation-target-ids',
        'events:fix-rebuild-determinism', 'events:backfill-grant-rules', 'events:backfill-special-leave-types',
        'events:backfill-workflow-drafted-backoffice-settings',
    ];

    private User $admin;

    private User $worker;

    private string $holidaySourceId;

    private string $specialRequestWorkflowId;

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

    private function bus(): CommandBus
    {
        return app(CommandBus::class);
    }

    /**
     * 6つの検出器の旧形式を、本番に近い順で作る。新しいコードで作った履歴を、旧形式の値に書き戻す(Command経由の行は整合する)。
     */
    private function buildCompositeLegacyState(): void
    {
        // 管理者はイベントで作る(グループの所属。役割の割当を直接書くと、作り直しで消える行になる)。
        $this->admin = $this->createEventAdmin('Release Admin');
        $this->worker = $this->createEventUser('Release Worker');

        // 祝日同期(dayChanges つき)。新しい形式の同期なので、行IDは変わらない(id_only の検査で確かめる)。
        $this->buildHolidaySync();

        // 1. 真偽値の旧項目名(isActive → enabled)。
        $this->bus()->dispatch(new ConfigureAssetNumberRule('laptop', 'PC', 4, false, $this->admin->id));
        $row = DB::table('stored_events')->where('event_class', 'asset_number_rule.configured')->first();
        $payload = json_decode($row->event_properties, true);
        $payload['enabled'] = $payload['isActive'];
        unset($payload['isActive']);
        DB::table('stored_events')->where('id', $row->id)->update(['event_properties' => json_encode($payload)]);

        // 2. 一括操作の対象行の旧い id(取消イベントの対象 id が旧い体系)。
        $this->legacyBulkOperation();

        // 3. 利用者の設定値(タイムゾーン)が未補正(作成のイベントからキーを取り除く)。
        $created = DB::table('stored_events')->where('event_class', 'user.created_manually')->where('aggregate_uuid', $this->worker->id)->first();
        $props = json_decode($created->event_properties, true);
        unset($props['attributes']['timezone']);
        DB::table('stored_events')->where('id', $created->id)->update(['event_properties' => json_encode($props)]);

        // 4. 特別休暇の種別(旧い整数の ID)と、整数の種別 ID を持つ付与ルール(イベント無し)・有給の付与ルール(イベント無し)。
        $this->insertLegacySpecialLeaveTypeRow(['name' => '慶弔休暇', 'is_active' => true, 'requires_grant' => true], '1');
        DB::table('special_leave_grant_rules')->insert([
            'id' => '1', 'special_leave_type_id' => '1', 'name' => '慶弔の付与', 'work_style_id' => null, 'min_attendance_rate' => 80,
            'first_grant_after_months' => 0, 'grant_cycle_months' => 12, 'expires_after_months' => null, 'is_active' => true,
            'created_at' => '2026-05-01 09:00:00', 'updated_at' => '2026-05-01 09:00:00',
        ]);
        DB::table('special_leave_grant_rule_steps')->insert([
            ['rule_id' => '1', 'continuous_service_months' => 0, 'grant_days' => 1, 'created_at' => '2026-05-01 09:00:00', 'updated_at' => '2026-05-01 09:00:00'],
        ]);
        DB::table('paid_leave_grant_rules')->insert([
            'id' => '1', 'name' => '全社・年度はじめ', 'work_style_id' => null, 'min_attendance_rate' => 80, 'first_grant_after_months' => 6,
            'grant_cycle_months' => 12, 'grant_cycle_type' => PaidLeaveGrantRule::CYCLE_TYPE_MASS_GRANT_MONTH, 'is_active' => true,
            'created_at' => '2026-04-01 09:00:00', 'updated_at' => '2026-05-01 09:00:00',
        ]);
        DB::table('paid_leave_grant_rule_steps')->insert([
            'rule_id' => '1', 'grant_category' => PaidLeaveGrantRuleStep::CATEGORY_NORMAL, 'continuous_service_months' => 6, 'grant_days' => 10,
            'created_at' => '2026-04-01 09:00:00', 'updated_at' => '2026-04-01 09:00:00',
        ]);
        DB::table('paid_leave_grant_policies')->insert([
            'version' => 'v1', 'continuous_service_months' => 6, 'grant_days' => 10.0, 'effective_from' => '2026-04-01', 'is_active' => true,
            'created_at' => '2026-04-01 08:00:00', 'updated_at' => '2026-04-01 08:00:00',
        ]);

        // 5. 特別休暇の申請の起票(種別 ID が整数。起票イベントの formData と、申請のイベントの種別 ID を整数に書き戻す)。
        $this->buildSpecialLeaveRequest();

        // 6. 申請時点のバックオフィスの設定が無い起票(申請種別マスタを持つ)。
        RequestType::query()->firstOrCreate(['code' => 'business_card'], [
            'name' => '名刺申請', 'form_schema' => [], 'is_active' => true, 'requires_backoffice_task' => true, 'backoffice_task_type' => 'business_card',
        ]);
        $this->bus()->dispatch(new DraftWorkflowRequest(
            requestTypeCode: 'business_card', applicantUserId: $this->admin->id, title: '旧い起票', formData: [],
        ));
        DB::table('stored_events')->where('event_class', 'workflow_request.drafted')->orderBy('id')->get()->each(function (object $row): void {
            $payload = json_decode((string) $row->event_properties, true);
            if (($payload['requestTypeId'] ?? null) !== null) {
                unset($payload['backofficeTaskSettings']);
                DB::table('stored_events')->where('id', $row->id)->update(['event_properties' => json_encode($payload)]);
            }
        });

        // 新設の派生表は、リリースの前は空(配備の前の状態を再現する)。
        foreach (self::NEW_TABLES as $table) {
            DB::table($table)->delete();
        }
        app(CorrectionPendingService::class)->forget();
    }

    private function buildHolidaySync(): void
    {
        // 祝日の同期は Command を直接発行する(HTTP の経路は使わない)。
        Http::fake([
            'https://example.com/holidays.ics' => Http::response("BEGIN:VCALENDAR\nVERSION:2.0\nBEGIN:VEVENT\nUID:uid-1\nDTSTART;VALUE=DATE:20260505\nSUMMARY:こどもの日\nEND:VEVENT\nEND:VCALENDAR\n", 200),
        ]);
        $source = $this->bus()->dispatch(new RegisterHolidayCalendarSource(
            name: '祝日', sourceKind: 'ics_url', icsUrl: 'https://example.com/holidays.ics', uploadedIcsPath: null, uploadedIcsFilename: null,
            registeredByUserId: $this->admin->id,
        ));
        $this->holidaySourceId = (string) $source->id;
        $this->bus()->dispatch(new CreateCompanyCalendar(
            name: '本社カレンダー', weekStartsOn: 1, fiscalYearStartMonth: 4, fiscalYearStartDay: 1, createdByUserId: $this->admin->id,
            holidayCalendarSourceId: $this->holidaySourceId, fiscalYear: 2026, startsOn: '2026-04-01', endsOn: '2027-03-31',
        ));
        $this->bus()->dispatch(new SyncHolidayCalendarSource($this->holidaySourceId, $this->admin->id));
    }

    /** 一括操作を適用して取り消し、対象行と取消イベントの id を旧い体系(ランダムな文字列)にする。 */
    private function legacyBulkOperation(): void
    {
        $this->bus()->dispatch(new CreateDefaultWorkStyle([], $this->admin->id));
        $workStyleId = (string) DB::table('work_styles')->value('id');
        $entries = array_map(fn (string $date) => [
            'user_id' => $this->worker->id, 'work_date' => $date, 'work_style_id' => $workStyleId, 'schedule_state' => 'WORK',
        ], ['2026-12-01', '2026-12-02']);
        $operationId = $this->bus()->dispatch(new ApplyCalendarBulkOperation('bulk_edit', ['entries' => $entries], 'skip_existing', 'テスト', $this->admin->id))->id;
        $this->bus()->dispatch(new RevertCalendarBulkOperation($operationId, $this->admin->id));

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
    }

    /**
     * 特別休暇の申請を、起票(種別は旧い整数)から作る。起票の反応で申請(`special_leave.requested`)が作られ、
     * その後、起票と申請の種別 ID を整数に書き戻す。
     */
    private function buildSpecialLeaveRequest(): void
    {
        $subjectId = (string) Str::uuid();
        $drafted = $this->bus()->dispatch(new DraftWorkflowRequest(
            requestTypeCode: null, applicantUserId: $this->worker->id, title: '特別休暇', formData: [
                'special_leave_type_id' => '1', 'leave_type' => 'full', 'dates' => ['2026-06-15'], 'reason' => null,
            ],
            approverUserId: $this->admin->id, subjectType: 'special_leave_request', subjectId: $subjectId,
        ));
        $this->specialRequestWorkflowId = (string) $drafted->id;

        $draftRow = DB::table('stored_events')->where('event_class', 'workflow_request.drafted')->where('aggregate_uuid', $this->specialRequestWorkflowId)->first();
        $payload = json_decode($draftRow->event_properties, true);
        $payload['formData']['special_leave_type_id'] = 1;
        DB::table('stored_events')->where('id', $draftRow->id)->update(['event_properties' => json_encode($payload)]);

        $requested = DB::table('stored_events')->where('event_class', 'special_leave.requested')->where('aggregate_uuid', $subjectId)->first();
        $props = json_decode($requested->event_properties, true);
        $props['specialLeaveTypeId'] = 1;
        DB::table('stored_events')->where('id', $requested->id)->update(['event_properties' => json_encode($props)]);
    }

    /** @return list<array<string, mixed>> */
    private function storedEvents(): array
    {
        return DB::table('stored_events')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    }

    /** @return array<string, array{count: int, hash: ?string}> 作り直しの対象の全表の件数とハッシュ(変わっていないことの確認)。 */
    private function readModelFingerprints(): array
    {
        $result = [];
        foreach ((new ReadModelRebuilder)->existingTables() as $table) {
            $result[$table] = (new ReadModelFingerprinter)->fingerprint($table);
        }

        return $result;
    }

    /** @return list<string> */
    private function backupTables(): array
    {
        return array_values(array_filter(
            array_column(Schema::getTables(), 'name'),
            fn (string $name) => str_starts_with($name, ReleaseMigrator::BACKUP_PREFIX)
                || str_starts_with($name, ReleaseMigrator::CORRECTIONS_BACKUP_PREFIX),
        ));
    }

    /** 旧形式の状態の確認: 6つの検出器がすべて陽性であること。 */
    private function assertAllSixPending(): void
    {
        $pending = array_keys(RebuildBlockers::pending());
        $this->assertSame([
            LegacyBooleanPropertyDetector::class, LegacyUserSettingsDetector::class, LegacyCalendarBulkOperationTargetIdDetector::class,
            LegacyGrantRuleDetector::class, LegacySpecialLeaveTypeDetector::class, LegacyWorkflowDraftedDetector::class,
        ], $pending);
    }

    private function assertNothingChanged(array $events, array $fingerprints): void
    {
        $this->assertSame($events, $this->storedEvents(), 'stored_events は元どおり');
        $this->assertSame($fingerprints, $this->readModelFingerprints(), 'ReadModel は元どおり');
    }

    public function test_the_composite_state_has_all_six_detectors_pending_and_every_rebuild_refuses(): void
    {
        $this->buildCompositeLegacyState();

        $this->assertAllSixPending();
        $this->assertTrue(app(CorrectionPendingService::class)->isPending());
        $this->artisan('read-models:rebuild', ['--dry-run' => true])->expectsOutputToContain(self::COMMAND)->assertExitCode(1);
        $this->artisan('projections:rebuild')->expectsOutputToContain(self::COMMAND)->assertExitCode(1);
    }

    public function test_the_dry_run_changes_nothing_and_keeps_no_backup(): void
    {
        $this->buildCompositeLegacyState();
        $events = $this->storedEvents();
        $fingerprints = $this->readModelFingerprints();

        $this->artisan(self::COMMAND)->expectsOutputToContain('試し実行')->assertExitCode(0);

        $this->assertNothingChanged($events, $fingerprints);
        $this->assertSame([], $this->backupTables(), 'バックアップ表も残らない');
        $this->assertAllSixPending();
    }

    public function test_the_execute_completes_and_leaves_the_state_the_release_promises(): void
    {
        $this->buildCompositeLegacyState();
        $sourceIdsBefore = DB::table('company_calendar_day_sources')->orderBy('id')->pluck('id')->all();
        $this->assertNotEmpty($sourceIdsBefore, '祝日同期の行がある');

        $this->artisan(self::COMMAND, ['--execute' => true])->expectsOutputToContain('検証に合格')->assertExitCode(0);

        // 保留が無くなり、補正待ちが解ける。
        $this->assertSame([], RebuildBlockers::pending());
        $this->assertFalse(app(CorrectionPendingService::class)->isPending());

        // バックアップ表は1組(stored_events・補正ログ)。
        $this->assertCount(2, $this->backupTables());

        // 新設の表が埋まる(休暇の申請の日・バックオフィスの設定)。
        $this->assertGreaterThan(0, DB::table('backoffice_workflow_task_settings')->count());
        $this->assertGreaterThan(0, DB::table('special_leave_request_days')->count());

        // 特別休暇の種別は uuid5 へ。申請の本体の種別 ID も uuid5(文字列)。
        $typeUuid = SpecialLeaveTypeIds::uuid5('1');
        $this->assertSame($typeUuid, DB::table('special_leave_types')->value('id'));
        $this->assertSame($typeUuid, DB::table('special_leave_grant_rules')->value('special_leave_type_id'));
        $form = json_decode((string) DB::table('workflow_requests')->where('id', $this->specialRequestWorkflowId)->value('form_data'), true);
        $this->assertSame($typeUuid, $form['special_leave_type_id']);

        // 祝日同期の行IDは変わらない(id_only)。
        $this->assertSame($sourceIdsBefore, DB::table('company_calendar_day_sources')->orderBy('id')->pluck('id')->all());

        // 真偽値の項目名と利用者の設定値は補正されている(新しい項目名・タイムゾーンのキー)。
        $asset = json_decode((string) DB::table('stored_events')->where('event_class', 'asset_number_rule.configured')->value('event_properties'), true);
        $this->assertArrayHasKey('isActive', $asset);
        $this->assertArrayNotHasKey('enabled', $asset);
        $this->assertArrayHasKey('timezone', json_decode((string) DB::table('stored_events')->where('event_class', 'user.created_manually')->where('aggregate_uuid', $this->worker->id)->value('event_properties'), true)['attributes']);
    }

    public function test_the_second_run_has_nothing_to_do_and_a_rebuild_dry_run_changes_nothing(): void
    {
        $this->buildCompositeLegacyState();
        $this->artisan(self::COMMAND, ['--execute' => true])->assertExitCode(0);
        $events = $this->storedEvents();
        $fingerprints = $this->readModelFingerprints();

        $this->artisan(self::COMMAND, ['--execute' => true])->expectsOutputToContain('対象なし')->assertExitCode(0);
        $this->assertCount(2, $this->backupTables(), '2回目はバックアップを作らない');
        $this->assertNothingChanged($events, $fingerprints);

        $this->artisan('read-models:rebuild', ['--dry-run' => true])->expectsOutputToContain('変更のあったテーブル0件')->assertExitCode(0);
        $this->assertNothingChanged($events, $fingerprints);
    }

    public function test_a_failure_in_the_middle_stage_rolls_everything_back_and_keeps_the_backup(): void
    {
        $this->buildCompositeLegacyState();
        $events = $this->storedEvents();
        $fingerprints = $this->readModelFingerprints();

        // 申請時点の設定の段(中間の段)の書き換えで止まるように、起票イベントの更新を拒否する(SQLite のトリガー)。
        DB::unprepared("CREATE TRIGGER inject_drafted_failure BEFORE UPDATE ON stored_events WHEN OLD.event_class = 'workflow_request.drafted' BEGIN SELECT RAISE(ABORT, 'injected failure'); END;");

        $this->artisan(self::COMMAND, ['--execute' => true])->expectsOutputToContain('injected failure')->assertExitCode(1);

        $this->assertNothingChanged($events, $fingerprints);
        $this->assertCount(2, $this->backupTables(), '失敗しても、バックアップ表は残る');
        $this->assertAllSixPending();
    }

    public function test_a_failure_in_the_last_stage_rolls_everything_back_and_keeps_the_backup(): void
    {
        $this->buildCompositeLegacyState();
        $events = $this->storedEvents();
        $fingerprints = $this->readModelFingerprints();

        // 作り直しの後の検査(時間の上限)で止まる。
        config(['read_model_rebuild.time_limit_minutes' => 0]);
        $this->artisan(self::COMMAND, ['--execute' => true])->assertExitCode(1);

        $this->assertNothingChanged($events, $fingerprints);
        $this->assertCount(2, $this->backupTables());
    }

    public function test_a_projector_that_changes_a_table_outside_the_allowed_set_fails_the_verification(): void
    {
        $this->buildCompositeLegacyState();
        $events = $this->storedEvents();
        $fingerprints = $this->readModelFingerprints();

        // 許可の外の表(devices)を書くProjectorを差し込む(再生のたびに1行増える)。
        app(Projectionist::class)->addProjector(new class extends Projector
        {
            public function onHolidayCalendarSourceSynced(HolidayCalendarSourceSynced $event): void
            {
                DB::table('devices')->insert([
                    'id' => (string) Str::uuid(), 'owner_type' => 'organization_shared', 'name' => '差し込み', 'device_type' => 'android',
                    'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        });

        $this->artisan(self::COMMAND, ['--execute' => true])->expectsOutputToContain('許可されていない表が変わりました')->assertExitCode(1);

        $this->assertNothingChanged($events, $fingerprints);
        $this->assertCount(2, $this->backupTables());
    }

    public function test_a_delete_correction_log_stops_the_release_before_anything_changes_and_keeps_no_backup(): void
    {
        $this->buildCompositeLegacyState();
        DB::table('stored_event_corrections')->insert([
            'correction_key' => 'test-delete', 'stored_event_id' => 999, 'operation' => 'delete',
            'aggregate_uuid' => null, 'aggregate_version' => null, 'event_class' => 'user.created_manually',
            'before_event_properties' => '{}', 'after_event_properties' => null, 'backup_table' => 'none', 'applied_at' => now(),
        ]);
        $events = $this->storedEvents();
        $fingerprints = $this->readModelFingerprints();

        $this->artisan(self::COMMAND, ['--execute' => true])->expectsOutputToContain('削除の補正ログがあるため中止します')->assertExitCode(1);

        $this->assertNothingChanged($events, $fingerprints);
        $this->assertSame([], $this->backupTables(), '事前条件で止まったので、バックアップ表は作られない');
    }

    public function test_a_snapshot_stops_the_release_before_the_backup_is_made(): void
    {
        $this->buildCompositeLegacyState();
        DB::table('snapshots')->insert([
            'aggregate_uuid' => (string) Str::uuid(), 'aggregate_version' => 1, 'state' => '{}', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $events = $this->storedEvents();
        $fingerprints = $this->readModelFingerprints();

        $this->artisan(self::COMMAND, ['--execute' => true])->expectsOutputToContain('snapshots')->assertExitCode(1);

        $this->assertNothingChanged($events, $fingerprints);
        $this->assertSame([], $this->backupTables(), '拒否したので、バックアップ表は残らない');
    }

    public function test_each_old_command_refuses_with_the_release_guidance_while_another_detector_is_pending(): void
    {
        $this->buildCompositeLegacyState();
        $events = $this->storedEvents();
        $fingerprints = $this->readModelFingerprints();

        foreach (self::OLD_COMMANDS as $command) {
            $this->artisan($command, ['--execute' => true])->expectsOutputToContain(self::COMMAND)->assertExitCode(1);
        }

        $this->assertNothingChanged($events, $fingerprints);
        $this->assertSame([], $this->backupTables(), '旧コマンドも、拒否のときはバックアップ表を残さない');
        $this->assertAllSixPending();
    }

    /**
     * 親の無い子の行(休憩・日次計算)を直接入れる。外部キーの検査を切って入れ、作り直しで消えることを確かめる(論点1)。
     */
    private function insertOrphanChildRows(): void
    {
        Schema::disableForeignKeyConstraints();
        DB::table('attendance_breaks')->insert([
            ['attendance_day_id' => (string) Str::uuid(), 'break_start_at' => '2026-06-01 12:00:00', 'break_end_at' => '2026-06-01 12:45:00', 'created_at' => '2026-11-21 10:00:00', 'updated_at' => '2026-11-21 10:00:00'],
            ['attendance_day_id' => (string) Str::uuid(), 'break_start_at' => '2026-06-02 12:00:00', 'break_end_at' => null, 'created_at' => '2026-11-21 10:00:00', 'updated_at' => '2026-11-21 10:00:00'],
        ]);
        DB::table('attendance_daily_calculations')->insert([
            'attendance_day_id' => (string) Str::uuid(), 'created_at' => '2026-11-21 10:00:00', 'updated_at' => '2026-11-21 10:00:00',
        ]);
        Schema::enableForeignKeyConstraints();
    }

    public function test_orphan_rows_a_device_heartbeat_and_the_holiday_source_pass_the_release_and_the_second_run(): void
    {
        $this->buildCompositeLegacyState();
        $this->insertOrphanChildRows();
        $device = $this->bus()->dispatch(new RegisterDevice(
            'organization_shared', null, 'Heartbeat Reader', 'android', ['punch_reader'], null, null, null, null, null, false, true, true, $this->admin,
        ))['device'];
        DeviceHeartbeat::query()->create(['device_id' => $device->id, 'last_seen_at' => '2026-12-03 08:00:00', 'app_version' => '9.9.9']);
        $sourceIdsBefore = DB::table('company_calendar_day_sources')->orderBy('id')->pluck('id')->all();
        $events = $this->storedEvents();
        $fingerprints = $this->readModelFingerprints();

        // 試し実行: 孤児の表ごとの件数が出て、何も変わらない。
        $this->artisan(self::COMMAND)
            ->expectsOutputToContain('孤児 2 行(attendance_breaks)')
            ->expectsOutputToContain('孤児 1 行(attendance_daily_calculations)')
            ->expectsOutputToContain('試し実行')
            ->assertExitCode(0);
        $this->assertNothingChanged($events, $fingerprints);

        // 本実行: 孤児は作り直しで消え、他は合格する。heartbeat は残る。
        $this->artisan(self::COMMAND, ['--execute' => true])->expectsOutputToContain('検証に合格')->assertExitCode(0);
        $this->assertSame([], RebuildBlockers::pending());
        // 親の無い行は消える(合成状態の正当な日次計算は残る)。
        $this->assertSame(0, DB::table('attendance_breaks')->whereNotIn('attendance_day_id', DB::table('attendance_days')->select('id'))->count());
        $this->assertSame(0, DB::table('attendance_daily_calculations')->whereNotIn('attendance_day_id', DB::table('attendance_days')->select('id'))->count());
        $this->assertDatabaseHas('device_heartbeats', ['device_id' => $device->id, 'app_version' => '9.9.9']);
        $this->assertSame($sourceIdsBefore, DB::table('company_calendar_day_sources')->orderBy('id')->pluck('id')->all());

        // 2回目は対象なし。作り直しの試し実行は変更0。
        $this->artisan(self::COMMAND, ['--execute' => true])->expectsOutputToContain('対象なし')->assertExitCode(0);
        $this->artisan('read-models:rebuild', ['--dry-run' => true])->expectsOutputToContain('変更のあったテーブル0件')->assertExitCode(0);
    }
}
