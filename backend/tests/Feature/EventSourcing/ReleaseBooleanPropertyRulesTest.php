<?php

namespace Tests\Feature\EventSourcing;

use App\Domain\AccessControl\Commands\CreateRoleAssignment;
use App\Domain\AccessControl\Commands\UpdateRoleAssignment;
use App\Domain\AssetNumbering\Commands\ConfigureAssetNumberRule;
use App\Domain\Attendance\Commands\CreateAttendanceDay;
use App\Domain\Attendance\Commands\CreateCompanyCalendar;
use App\Domain\Attendance\Commands\CreateDefaultWorkStyle;
use App\Domain\Attendance\Commands\RecordAttendancePunch;
use App\Domain\Attendance\Commands\UpdateCompanyCalendar;
use App\Domain\Device\Commands\RegisterDevice;
use App\Domain\Device\Commands\UpdateDeviceSettings;
use App\Domain\EventSourcing\CommandBus;
use App\Domain\EventSourcing\Rebuild\BooleanPropertyConverter;
use App\Domain\EventSourcing\Rebuild\LegacyBooleanPropertyDetector;
use App\Domain\EventSourcing\Rebuild\ReadModelFingerprinter;
use App\Domain\EventSourcing\Rebuild\ReadModelRebuilder;
use App\Domain\UserManagement\Commands\CreateGroupType;
use App\Domain\UserManagement\Commands\SetPaidLeaveAutoGrantEnabled;
use App\Domain\UserManagement\Commands\UpdateGroupType;
use App\Models\AdminCommandRun;
use App\Models\Role;
use App\Models\User;
use App\Services\EventSourcing\ReadModelRebuildRunService;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Feature\EventSourcing\Concerns\BuildsReadModelRebuildFixtures;
use Tests\TestCase;

/**
 * リリース移行(`events:migrate-release`)の経路で、旧項目名の真偽値のイベントの書き換え(段1)の規則を確かめるテスト。
 * 単独の移行コマンドは削除済み(docs/changesets/20261204-test-speed-and-migration-cleanup 論点B)。
 * 旧い形式の入力→新しい形式の結果と、補えない・対応が付かない場合に何も変えずに止まることを確かめる。
 */
class ReleaseBooleanPropertyRulesTest extends TestCase
{
    private const RELEASE_COMMAND = 'events:migrate-release';

    use BuildsReadModelRebuildFixtures;
    use DatabaseMigrations;

    private const COMMAND = 'events:migrate-release';

    /**
     * 新しい項目名 => 旧項目名(このテストが独立に持つ逆引き。`BooleanPropertyConverter::RULES` の写しではない)。
     *
     * @var array<string, array{top?: array<string, string>, arrays?: array<string, array<string, string>>}>
     */
    private const OLD_NAMES = [
        'device.registered' => ['top' => ['allowsOffline' => 'allowOffline', 'requiresLocation' => 'requireLocation', 'punchTypeAutoDetectionEnabled' => 'autoDetectPunchType']],
        'device.settings_updated' => ['top' => ['allowsOffline' => 'allowOffline', 'requiresLocation' => 'requireLocation', 'punchTypeAutoDetectionEnabled' => 'autoDetectPunchType']],
        'attendance_punch.recorded' => ['top' => ['isOffline' => 'offline']],
        'company_calendar.created' => ['top' => ['allowsDailyHolidayOverride' => 'allowDailyHolidayOverride']],
        'company_calendar.updated' => ['top' => ['allowsDailyHolidayOverride' => 'allowDailyHolidayOverride']],
        'group_type.created' => ['top' => ['requiresPrimaryMembership' => 'primaryMembershipRequired']],
        'group_type.updated' => ['top' => ['requiresPrimaryMembership' => 'primaryMembershipRequired']],
        'role_assignment.created' => ['top' => ['includesDescendants' => 'includeDescendants']],
        'role_assignment.updated' => ['top' => ['includesDescendants' => 'includeDescendants']],
        'asset_number_rule.configured' => ['top' => ['isActive' => 'enabled']],
        'work_style.created' => ['arrays' => ['attributes' => ['is_system_generated' => 'system_generated']]],
        'attendance_day.calculated' => ['arrays' => ['calculation' => ['has_core_time_violation' => 'core_time_violation']]],
        'system_settings.updated' => ['arrays' => [
            'before' => ['prohibits_self_privileged_role_assignment' => 'prohibit_self_privileged_role_assignment'],
            'after' => ['prohibits_self_privileged_role_assignment' => 'prohibit_self_privileged_role_assignment'],
        ]],
        'external_integration_connection.created' => ['arrays' => ['after' => ['publishing_enabled' => 'enabled']]],
        'external_integration_connection.updated' => ['arrays' => [
            'before' => ['publishing_enabled' => 'enabled'],
            'after' => ['publishing_enabled' => 'enabled'],
        ]],
        'external_integration_connection.deleted' => ['arrays' => ['before' => ['publishing_enabled' => 'enabled']]],
    ];

    private User $admin;

    private User $worker;

    /** @var array<int, array<string, mixed>> 書き換え前の(新項目名の)行ごとの payload。id => payload */
    private array $expectedPayloads = [];

    /** @var list<int> 旧キーが無い古いイベントを再現するため、新キーを丸ごと取り除いた行の id */
    private array $legacyMissingIds = [];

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

    public function test_the_conversion_table_matches_the_events_in_the_changeset_table(): void
    {
        $this->assertEqualsCanonicalizing(array_keys(self::OLD_NAMES), BooleanPropertyConverter::eventClasses());
        foreach (BooleanPropertyConverter::RULES as $class => $rule) {
            $expected = self::OLD_NAMES[$class];
            $this->assertSame(array_flip($expected['top'] ?? []), $rule['top'] ?? [], "{$class} のトップレベルの変換");
            $arrays = [];
            foreach ($rule['arrays'] ?? [] as $name => $arrayRule) {
                $arrays[$name] = array_flip($arrayRule['rename']);
            }
            $this->assertSame($expected['arrays'] ?? [], $arrays, "{$class} の配列の変換");
        }
        // 同名のキーを使う別のイベントは対象外。
        $this->assertNotContains('user.paid_leave_auto_grant_enabled_set', BooleanPropertyConverter::eventClasses());
        // 補う値の一覧。
        $defaults = [];
        foreach (BooleanPropertyConverter::RULES as $class => $rule) {
            foreach ($rule['defaults'] ?? [] as $key => $value) {
                $defaults["{$class}.{$key}"] = $value;
            }
            foreach ($rule['arrays'] ?? [] as $name => $arrayRule) {
                foreach ($arrayRule['defaults'] ?? [] as $key => $value) {
                    $defaults["{$class}.{$name}.{$key}"] = $value;
                }
            }
        }
        $this->assertSame([
            'attendance_punch.recorded.isOffline' => false,
            'company_calendar.created.allowsDailyHolidayOverride' => true,
            'company_calendar.updated.allowsDailyHolidayOverride' => true,
            'attendance_day.calculated.calculation.has_core_time_violation' => false,
        ], $defaults);
    }

    public function test_rows_with_both_old_and_new_keys_stop_the_command_without_changes(): void
    {
        $this->buildLegacyHistory();
        $id = (int) DB::table('stored_events')->where('event_class', 'attendance_punch.recorded')->orderBy('id')->value('id');
        $payload = json_decode(DB::table('stored_events')->where('id', $id)->value('event_properties'), true);
        $payload['isOffline'] = true;
        $payload['offline'] = true;
        DB::table('stored_events')->where('id', $id)->update(['event_properties' => json_encode($payload)]);
        $before = $this->snapshot();

        foreach ([[], ['--execute' => true]] as $options) {
            $this->artisan(self::RELEASE_COMMAND, $options)->assertExitCode(1);
        }

        $this->assertEquals($before, $this->snapshot());
        $this->assertSame([], $this->backupTables());
        $this->assertSame(2, AdminCommandRun::query()->where('command_name', self::RELEASE_COMMAND)->where('status', 'failed')->count());
    }

    public function test_a_row_missing_a_required_key_without_a_default_is_listed_refuses_execute_and_blocks_rebuilds(): void
    {
        $this->buildLegacyHistory();
        $id = (int) DB::table('stored_events')->where('event_class', 'device.registered')->orderBy('id')->value('id');
        $payload = json_decode(DB::table('stored_events')->where('id', $id)->value('event_properties'), true);
        unset($payload['allowOffline'], $payload['allowsOffline']);
        DB::table('stored_events')->where('id', $id)->update(['event_properties' => json_encode($payload)]);
        $before = $this->snapshot();

        // リリース移行は、補えない行があれば試し実行でも止まる(何も書かない)。
        $this->artisan(self::RELEASE_COMMAND)
            ->expectsOutputToContain('補えない行が1件あります')
            ->assertExitCode(1);

        $this->artisan(self::RELEASE_COMMAND, ['--execute' => true])->assertExitCode(1);
        $this->assertEquals($before, $this->snapshot());
        $this->assertSame([], $this->backupTables());

        $this->assertGreaterThan(0, (new LegacyBooleanPropertyDetector)->count());
        $this->artisan('read-models:rebuild')->assertExitCode(1);
        $this->artisan('projections:rebuild')->assertExitCode(1);
    }

    // ---- 履歴の組み立て ----

    protected function buildLegacyHistory(): void
    {
        $bus = app(CommandBus::class);
        $this->admin = $this->createEventAdmin('Boolean Admin');
        $this->worker = $this->createEventUser('Boolean Worker');
        $actor = $this->admin->id;

        // 端末: 既定値(allow=true, require=false, auto=false)と逆の値を使う。2台目は別の組み合わせ(キーの取り違えを検出する)。
        $deviceA = $bus->dispatch(new RegisterDevice('organization_shared', null, 'Reader A', 'android', ['punch_reader'], null, null, null, null, null, false, true, true, $actor))['device'];
        $bus->dispatch(new UpdateDeviceSettings($deviceA->id, 'Reader A2', null, null, null, null, null, false, true, true, $actor));
        $bus->dispatch(new RegisterDevice('organization_shared', null, 'Reader B', 'android', ['punch_reader'], null, null, null, null, null, true, true, false, $actor));

        // 会社カレンダー: 1つ目は false(既定 true と逆)、2つ目は未指定(旧イベントでは allowDailyHolidayOverride が無く、Projector が true にしていた)。
        $bus->dispatch(new CreateCompanyCalendar('Calendar False', 1, 4, 1, $actor, null, null, false));
        $calendarA = DB::table('company_calendars')->where('name', 'Calendar False')->value('id');
        $bus->dispatch(new UpdateCompanyCalendar($calendarA, 'Calendar False 2', 1, 4, 1, null, $actor, null, false));
        $bus->dispatch(new CreateCompanyCalendar('Calendar Default', 1, 4, 1, $actor));

        // グループ種別・ロール割当。
        $bus->dispatch(new CreateGroupType('TYPE_PRIMARY', 'Primary', 10, 'limited', 1, true, 1, $actor));
        $bus->dispatch(new CreateGroupType('TYPE_PLAIN', 'Plain', 11, 'unlimited', null, false, null, $actor));
        $typeId = (int) DB::table('group_types')->where('code', 'TYPE_PRIMARY')->value('id');
        $bus->dispatch(new UpdateGroupType($typeId, 'Primary 2', 10, 'active', 'limited', 1, true, 1, $actor));
        $roleId = (int) Role::query()->where('code', Role::EMPLOYEE)->value('id');
        $groupId = (string) DB::table('groups')->where('code', 'ALL_USERS')->value('id');
        $assignmentId = (string) Str::uuid();
        $bus->dispatch(new CreateRoleAssignment($assignmentId, 'user', $this->worker->id, $roleId, 'group', $groupId, true, null, null, $actor));
        $bus->dispatch(new UpdateRoleAssignment($assignmentId, 'group', $groupId, true, null, null, $actor));

        // 資産番号ルール(isActive=false)。
        $bus->dispatch(new ConfigureAssetNumberRule('laptop', 'PC', 4, false, $actor));

        // 標準の働き方(WorkStyleCreated の attributes.is_system_generated=true)。
        $bus->dispatch(new CreateDefaultWorkStyle([], $actor));

        // 打刻(isOffline=true と false)、手入力の日次勤怠(計算イベントが出る)。
        $bus->dispatch(new RecordAttendancePunch($this->worker->id, '2026-09-01', 'clock_in', '2026-09-01T09:00:00+09:00', 'device', null, $deviceA->id, null, $actor, true));
        $bus->dispatch(new RecordAttendancePunch($this->worker->id, '2026-09-02', 'clock_in', '2026-09-02T09:00:00+09:00', 'device', null, $deviceA->id, null, $actor, false));
        $bus->dispatch(new CreateAttendanceDay($this->worker->id, '2026-09-03', '2026-09-03T09:00:00+09:00', '2026-09-03T18:00:00+09:00', [], null, null, [], 'test', $actor));
        $bus->dispatch(new CreateAttendanceDay($this->worker->id, '2026-09-04', '2026-09-04T09:00:00+09:00', '2026-09-04T18:00:00+09:00', [], null, null, [], 'test', $actor));

        // 同名のキー(enabled)を持つ対象外のイベント。
        $bus->dispatch(new SetPaidLeaveAutoGrantEnabled($this->worker->id, false, $actor));

        // システム設定・外部連携(監査イベントのみ。正データは直接更新)。
        $this->actingAsEventUser($this->admin);
        $this->putJson('/api/admin/system-settings', ['default_timezone' => 'Asia/Tokyo', 'prohibits_self_privileged_role_assignment' => true])->assertOk();
        $connection = $this->postJson('/api/admin/external-integration-connections', [
            'provider' => 'freee', 'name' => 'freee', 'auth_type' => 'api_key', 'api_key' => 'secret', 'publishing_enabled' => true,
        ])->assertCreated()->json('id');
        $this->patchJson("/api/admin/external-integration-connections/{$connection}", ['publishing_enabled' => false])->assertOk();
        $this->deleteJson("/api/admin/external-integration-connections/{$connection}")->assertSuccessful();

        // 履歴の値を既定値と逆にそろえる(自然には作れない値)。ReadModel は、そろえた履歴から作り直す。
        $this->forceValues();
        $this->artisan('read-models:rebuild')->assertExitCode(0);
        $this->assertSame(0, (new LegacyBooleanPropertyDetector)->count());

        $this->toLegacy();
    }

    /** 計算イベントの has_core_time_violation と WorkStyleCreated の is_system_generated を、既定値と逆(true)にする。 */
    private function forceValues(): void
    {
        $violation = true;
        foreach (DB::table('stored_events')->where('event_class', 'attendance_day.calculated')->orderBy('id')->get() as $row) {
            $payload = json_decode($row->event_properties, true);
            if ($violation && $payload['calculation']['has_core_time_violation'] === false) {
                $payload['calculation']['has_core_time_violation'] = true;
                DB::table('stored_events')->where('id', $row->id)->update(['event_properties' => json_encode($payload)]);
                $violation = false;
            }
        }
        $this->assertFalse($violation, '計算イベントが少なくとも1件ある');
    }

    /** 対象のイベントの行を旧項目名に書き戻す(全て、先に保存した新項目名の payload と比べるため id => payload を残す)。 */
    private function toLegacy(): void
    {
        $this->expectedPayloads = [];
        $this->legacyMissingIds = [];
        // 旧キーが無い古いイベントを再現する行(既定値と同じ値の最初の1件だけ、新キーを取り除く。取り除いても Projector の既定値と同じ状態になる)。
        $dropCandidates = [
            'attendance_punch.recorded' => fn (array $p) => $p['isOffline'] === false,
            'company_calendar.created' => fn (array $p) => $p['name'] === 'Calendar Default' && $p['allowsDailyHolidayOverride'] === true,
            'attendance_day.calculated' => fn (array $p) => $p['calculation']['has_core_time_violation'] === false,
        ];
        $dropped = [];

        foreach (DB::table('stored_events')->whereIn('event_class', array_keys(self::OLD_NAMES))->orderBy('id')->get() as $row) {
            $class = $row->event_class;
            $new = json_decode($row->event_properties, true);
            $payload = $new;
            $drop = isset($dropCandidates[$class]) && ! isset($dropped[$class]) && $dropCandidates[$class]($new);

            foreach (self::OLD_NAMES[$class]['top'] ?? [] as $newName => $oldName) {
                if (array_key_exists($newName, $payload)) {
                    $payload = $this->renameKey($payload, $newName, $oldName);
                    if ($drop) {
                        unset($payload[$oldName]);
                    }
                }
            }
            foreach (self::OLD_NAMES[$class]['arrays'] ?? [] as $array => $map) {
                if (isset($payload[$array]) && is_array($payload[$array])) {
                    foreach ($map as $newName => $oldName) {
                        if (array_key_exists($newName, $payload[$array])) {
                            $payload[$array] = $this->renameKey($payload[$array], $newName, $oldName);
                            if ($drop) {
                                unset($payload[$array][$oldName]);
                            }
                        }
                    }
                }
            }
            if ($drop) {
                $dropped[$class] = true;
                $this->legacyMissingIds[] = (int) $row->id;
            }

            $this->expectedPayloads[(int) $row->id] = $new;
            DB::table('stored_events')->where('id', $row->id)->update(['event_properties' => json_encode($payload)]);
        }
        $this->assertCount(3, $this->legacyMissingIds, '旧キーが無い行を3種類とも再現できた');
    }

    /**
     * キーの位置を保って名前を変える。
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function renameKey(array $data, string $from, string $to): array
    {
        $result = [];
        foreach ($data as $key => $value) {
            $result[$key === $from ? $to : $key] = $value;
        }

        return $result;
    }

    /** @return array<string, int> 変換の対象になる行数(旧項目名に書き戻した行数) */
    private function expectedCounts(): array
    {
        $counts = array_count_values(array_map(
            fn (int $id) => (string) DB::table('stored_events')->where('id', $id)->value('event_class'),
            array_keys($this->expectedPayloads),
        ));
        ksort($counts);

        return $counts;
    }

    /** @param  list<string>  $values */
    private function sorted(array $values): array
    {
        sort($values);

        return $values;
    }

    // ---- 確認 ----

    private function assertReadModelValues(): void
    {
        $a = DB::table('devices')->where('name', 'Reader A2')->first();
        $this->assertSame([0, 1, 1], [(int) $a->allows_offline, (int) $a->requires_location, (int) $a->punch_type_auto_detection_enabled]);
        $b = DB::table('devices')->where('name', 'Reader B')->first();
        $this->assertSame([1, 1, 0], [(int) $b->allows_offline, (int) $b->requires_location, (int) $b->punch_type_auto_detection_enabled]);

        $offline = DB::table('attendance_punches')->orderBy('punched_at')->pluck('is_offline')->map(fn ($v) => (int) $v)->all();
        $this->assertSame([1, 0], $offline);

        $this->assertSame(0, (int) DB::table('company_calendars')->where('name', 'Calendar False 2')->value('allows_daily_holiday_override'));
        $this->assertSame(1, (int) DB::table('company_calendars')->where('name', 'Calendar Default')->value('allows_daily_holiday_override'));

        $this->assertSame(1, (int) DB::table('group_types')->where('code', 'TYPE_PRIMARY')->value('requires_primary_membership'));
        $this->assertSame(0, (int) DB::table('group_types')->where('code', 'TYPE_PLAIN')->value('requires_primary_membership'));
        $this->assertSame(1, (int) DB::table('role_assignments')->where('subject_id', $this->worker->id)->value('includes_descendants'));

        $this->assertSame(1, (int) DB::table('work_styles')->where('is_default', true)->value('is_system_generated'));
        $this->assertGreaterThan(0, DB::table('attendance_daily_calculations')->where('has_core_time_violation', true)->count());
        $this->assertGreaterThan(0, DB::table('attendance_daily_calculations')->where('has_core_time_violation', false)->count());
        $this->assertSame(0, (int) DB::table('asset_number_rules')->where('category', 'laptop')->value('is_active'));
    }

    /** @return array<string, array{count: int, hash: string}|null> */
    private function readModelFingerprints(): array
    {
        $fingerprinter = new ReadModelFingerprinter;
        $result = [];
        foreach ((new ReadModelRebuilder)->existingTables() as $table) {
            $result[$table] = $fingerprinter->fingerprint($table);
        }

        return $result;
    }

    /** @return array<string, array<int, array<string, mixed>>> */
    private function snapshot(): array
    {
        return ['stored_events' => $this->storedEvents(), 'devices' => $this->rows('devices'), 'users' => $this->rows('users')];
    }

    /** @return array<int, array<string, mixed>> id => 行 */
    private function storedEvents(string $table = 'stored_events'): array
    {
        $rows = [];
        foreach (DB::table($table)->orderBy('id')->get() as $row) {
            $rows[(int) $row->id] = (array) $row;
        }

        return $rows;
    }

    /** @return array<int, array<string, mixed>> */
    private function rows(string $table): array
    {
        return DB::table($table)->get()->map(fn ($row) => (array) $row)->all();
    }

    /** @return list<string> */
    private function backupTables(): array
    {
        return array_values(array_filter(
            array_map(fn (array $table) => $table['name'], Schema::getTables()),
            fn (string $name) => str_starts_with($name, 'stored_events_backup_'),
        ));
    }
}
