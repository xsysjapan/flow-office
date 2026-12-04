<?php

namespace Tests\Feature\EventSourcing;

use App\Domain\Attendance\Commands\ApplyCalendarBulkOperation;
use App\Domain\Attendance\Commands\CreateDefaultWorkStyle;
use App\Domain\Attendance\Commands\RevertCalendarBulkOperation;
use App\Domain\Attendance\Projectors\CalendarBulkOperationProjector;
use App\Domain\EventSourcing\CommandBus;
use App\Domain\EventSourcing\Rebuild\LegacyCalendarBulkOperationTargetIdDetector;
use App\Domain\EventSourcing\Rebuild\LegacyUserSettingsDetector;
use App\Domain\EventSourcing\Rebuild\ReadModelRebuilder;
use App\Domain\EventSourcing\Rebuild\ReleaseMigrator;
use App\Domain\SystemSettings\Aggregates\SystemSettingsAuditAggregate;
use App\Domain\UserManagement\Commands\ApplyExternalHrImport;
use App\Domain\UserManagement\Commands\ChangeFieldAuthority;
use App\Domain\UserManagement\Commands\RecordSsoLogin;
use App\Domain\UserManagement\Commands\SyncUsersFromMs365;
use App\Domain\UserManagement\Commands\UpdateUserProfile;
use App\Domain\UserManagement\Graph\MicrosoftGraphClient;
use App\Domain\UserManagement\Graph\MicrosoftGraphUser;
use App\Domain\UserManagement\Handlers\SyncUsersFromMs365Handler;
use App\Domain\UserManagement\Services\StandardGroupMembershipRecorder;
use App\Models\SystemSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\EventSourcing\Concerns\BuildsReadModelRebuildFixtures;
use Tests\TestCase;

/**
 * リリース移行(`events:migrate-release`)の経路で、利用者の設定値の補正(段2。タイムゾーン・テナントIDの判定)の規則を確かめるテスト。
 * 単独の移行コマンドは削除済み(docs/changesets/20261204-test-speed-and-migration-cleanup 論点B)。
 * 旧い形式の入力→新しい形式の結果と、補えない・対応が付かない場合に何も変えずに止まることを確かめる。
 */
class ReleaseUserSettingsRulesTest extends TestCase
{
    use BuildsReadModelRebuildFixtures;
    use DatabaseMigrations;

    private const USER_COMMAND = 'events:migrate-release';

    private const BULK_COMMAND = 'events:migrate-release';

    private const COMBINED_COMMAND = 'events:migrate-release';

    private const RELEASE_COMMAND = 'events:migrate-release';

    private const TARGETS = 'calendar_bulk_operation_targets';

    private const USER_EVENT_CLASSES = ['user.created_manually', 'user.onboarded_as_admin', 'user.created_from_sso_login', 'user.synced_from_ms365', 'user.sso_account_linked', 'external_hr.import_applied'];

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
        SystemSetting::current()->update(['default_timezone' => 'Europe/London', 'm365_tenant_id' => 'tenant-A']);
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

    /** 旧コードの状態にする: タイムゾーン・テナントIDのキーを消す(HR取込は新規の行のtimezone)。 */
    private function stripKeys(): void
    {
        foreach (DB::table('stored_events')->whereIn('event_class', self::USER_EVENT_CLASSES)->get() as $event) {
            $payload = json_decode($event->event_properties, true, 512, JSON_THROW_ON_ERROR);
            unset($payload['timezone'], $payload['attributes']['timezone'], $payload['externalTenantId']);
            foreach ($payload['rows'] ?? [] as $i => $row) {
                unset($payload['rows'][$i]['timezone']);
            }
            DB::table('stored_events')->where('id', $event->id)->update(['event_properties' => json_encode($payload)]);
        }
    }

    /** @return array<string, mixed> */
    private function payloadOf(string $eventClass, int $index = 0): array
    {
        $row = DB::table('stored_events')->where('event_class', $eventClass)->orderBy('id')->skip($index)->first();

        return json_decode((string) $row->event_properties, true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array<int, array<string, mixed>> */
    private function storedEvents(): array
    {
        return DB::table('stored_events')->orderBy('id')->get()->keyBy('id')->map(fn ($row) => (array) $row)->all();
    }

    /** 時刻列(作り直しで変わる)を除いた表の行。 */
    private function tableRows(string $table): array
    {
        return DB::table($table)->orderBy($table === 'users' ? 'id' : 'external_subject_id')->get()->map(function ($row) use ($table) {
            $row = (array) $row;
            unset($row['created_at'], $row['updated_at']);
            if ($table === 'external_identities') {
                unset($row['id']); // 自動採番の主キーは作り直しで変わる
            }

            return $row;
        })->all();
    }

    /** @return list<string> */
    private function backupTables(): array
    {
        return array_values(array_filter(
            array_column(Schema::getTables(), 'name'),
            fn (string $name) => str_starts_with($name, ReleaseMigrator::BACKUP_PREFIX),
        ));
    }

    private function correctionLogCount(string $key): int
    {
        return DB::table('stored_event_corrections')->where('correction_key', $key)->count();
    }

    /** 設定の更新をイベントとして記録し、ライブの設定も同じ値にする(設定の履歴の前提データ)。 */
    private function recordTimezoneSetting(string $before, string $after, string $actorId): void
    {
        SystemSettingsAuditAggregate::retrieve((string) Str::uuid())->recordUpdate(['default_timezone' => $before], ['default_timezone' => $after], $actorId)->persist();
        SystemSetting::current()->update(['default_timezone' => $after]);
    }

    /** 設定を変えてから作り直しの試し実行をし、全表が変わらないことを確かめる。 */
    private function assertRebuildUnchanged(): void
    {
        $summary = (new ReadModelRebuilder)->rebuild(true);
        $this->assertSame([], array_column(array_filter($summary['tables'], fn (array $row) => $row['changed']), 'table'));
    }

    /** @param  array<int, MicrosoftGraphUser>  $users */
    private function syncFromMs365(array $users): void
    {
        $client = new class($users) implements MicrosoftGraphClient
        {
            public function __construct(private readonly array $users) {}

            public function listUsers(): iterable
            {
                return $this->users;
            }
        };
        (new SyncUsersFromMs365Handler($client, app(StandardGroupMembershipRecorder::class)))->handle(new SyncUsersFromMs365);
    }

    // ---- 試し実行・実行・冪等 ----

    // ---- タイムゾーンの値の決め方 ----

    public function test_a_user_whose_timezone_was_changed_later_is_restored_from_the_settings_history_and_the_others_use_the_live_value(): void
    {
        $admin = $this->createEventUser('Admin');
        $a = $this->createEventUser('User A');
        // 作成の後に設定を変え(履歴: Asia/Tokyo → Europe/Paris)、その後に作った利用者Bと、Aのプロフィール更新(タイムゾーン)を記録する。
        $this->recordTimezoneSetting('Asia/Tokyo', 'Europe/Paris', $admin->id);
        $b = $this->createEventUser('User B');
        $this->bus()->dispatch(new UpdateUserProfile($a->id, ['timezone' => 'America/Chicago'], $admin->id));
        DB::table('users')->where('id', $b->id)->update(['timezone' => 'Asia/Seoul']);
        $this->stripKeys();

        $this->artisan(self::RELEASE_COMMAND)
            ->assertExitCode(0);
        $this->artisan(self::RELEASE_COMMAND, ['--execute' => true])->assertExitCode(0);

        $timezones = [];
        foreach (DB::table('stored_events')->where('event_class', 'user.created_manually')->orderBy('id')->get() as $row) {
            $timezones[$row->aggregate_uuid] = json_decode($row->event_properties, true)['attributes']['timezone'];
        }
        // A: 後にタイムゾーンを書くイベントがあるので、作成の時点の設定(最初の更新の before)。B: ライブの値。管理者: ライブの値。
        $this->assertSame('Asia/Tokyo', $timezones[$a->id]);
        $this->assertSame('Asia/Seoul', $timezones[$b->id]);
        $this->assertSame('Europe/London', $timezones[$admin->id]);
        $this->assertSame('America/Chicago', User::query()->findOrFail($a->id)->timezone);
        $this->assertRebuildUnchanged();
    }

    public function test_the_history_uses_the_last_update_before_the_event(): void
    {
        $admin = $this->createEventUser('Admin');
        $this->recordTimezoneSetting('Asia/Tokyo', 'Europe/Paris', $admin->id);
        $a = $this->createEventUser('User A');
        $this->recordTimezoneSetting('Europe/Paris', 'America/Denver', $admin->id);
        $this->bus()->dispatch(new UpdateUserProfile($a->id, ['timezone' => 'America/Chicago'], $admin->id));
        $this->stripKeys();

        $this->artisan(self::RELEASE_COMMAND, ['--execute' => true])->assertExitCode(0);

        $created = DB::table('stored_events')->where('event_class', 'user.created_manually')->where('aggregate_uuid', $a->id)->value('event_properties');
        $this->assertSame('Europe/Paris', json_decode($created, true)['attributes']['timezone']);
        $this->assertRebuildUnchanged();
    }

    public function test_external_hr_import_new_rows_get_the_timezone_and_existing_rows_do_not(): void
    {
        foreach (['display_name', 'email'] as $field) {
            $this->bus()->dispatch(new ChangeFieldAuthority($field, 'EXTERNAL_HR', 'csv', null));
        }
        $admin = $this->createEventUser('HR Admin');
        $existing = $this->createEventUser('HR Existing');
        $this->bus()->dispatch(new ApplyExternalHrImport((string) Str::uuid(), [
            ['external_subject_id' => 'hr-new', 'changes' => ['display_name' => 'HR New', 'email' => 'hr-new@example.com']],
            ['external_subject_id' => 'hr-existing', 'user_id' => $existing->id, 'changes' => ['display_name' => 'HR Existing 2']],
        ], $admin->id));
        DB::table('users')->where('email', 'hr-new@example.com')->update(['timezone' => 'Asia/Seoul']);
        $this->stripKeys();
        $this->assertSame(3, (new LegacyUserSettingsDetector)->count());

        $this->artisan(self::RELEASE_COMMAND, ['--execute' => true])->assertExitCode(0);

        $rows = $this->payloadOf('external_hr.import_applied')['rows'];
        $this->assertTrue($rows[0]['is_new']);
        $this->assertSame('Asia/Seoul', $rows[0]['timezone']);
        $this->assertFalse($rows[1]['is_new']);
        $this->assertArrayNotHasKey('timezone', $rows[1]);
        $this->assertSame(0, (new LegacyUserSettingsDetector)->count());
        $this->assertRebuildUnchanged();
    }

    public function test_a_synced_event_that_does_not_create_the_user_uses_the_settings_history(): void
    {
        $user = $this->createEventUser('Synced Existing');
        DB::table('users')->where('id', $user->id)->update(['entra_user_id' => 'entra-ex']);
        $this->syncFromMs365([new MicrosoftGraphUser('entra-ex', 'Synced Existing', $user->email, null, null, true)]);
        DB::table('users')->where('id', $user->id)->update(['timezone' => 'Asia/Seoul']);
        $this->stripKeys();

        $this->artisan(self::RELEASE_COMMAND, ['--execute' => true])->assertExitCode(0);

        // 新規作成にならない synced は、履歴(更新が無いのでライブの設定)。作成のイベントは、後に書くイベントが無いのでライブの利用者の値。
        $this->assertSame('Europe/London', $this->payloadOf('user.synced_from_ms365')['timezone']);
        $this->assertSame('Asia/Seoul', $this->payloadOf('user.created_manually')['attributes']['timezone']);
        $this->assertSame('tenant-A', $this->payloadOf('user.synced_from_ms365')['externalTenantId']);
        $this->assertRebuildUnchanged();
    }

    public function test_a_synced_event_that_creates_the_user_uses_the_live_timezone(): void
    {
        $this->syncFromMs365([new MicrosoftGraphUser('entra-new', '同期太郎', 'sync@example.com', null, null, true)]);
        DB::table('users')->where('entra_user_id', 'entra-new')->update(['timezone' => 'Asia/Seoul']);
        $this->stripKeys();

        $this->artisan(self::RELEASE_COMMAND, ['--execute' => true])->assertExitCode(0);

        $this->assertSame('Asia/Seoul', $this->payloadOf('user.synced_from_ms365')['timezone']);
        $this->assertRebuildUnchanged();
    }

    // ---- テナントID ----

    public function test_a_missing_tenant_id_key_is_filled_with_an_explicit_null_when_the_live_value_is_null(): void
    {
        SystemSetting::current()->update(['m365_tenant_id' => null]);
        $this->bus()->dispatch(new RecordSsoLogin('entra-null', 'SSO Null', 'null@example.com'));
        $this->assertNull($this->payloadOf('user.created_from_sso_login')['externalTenantId']);
        $this->stripKeys();
        $this->assertArrayNotHasKey('externalTenantId', $this->payloadOf('user.created_from_sso_login'));

        $this->artisan(self::RELEASE_COMMAND, ['--execute' => true])->assertExitCode(0);

        $payload = $this->payloadOf('user.created_from_sso_login');
        $this->assertArrayHasKey('externalTenantId', $payload);
        $this->assertNull($payload['externalTenantId']);
        $this->assertSame(0, (new LegacyUserSettingsDetector)->count());
        SystemSetting::current()->update(['m365_tenant_id' => 'tenant-B']);
        $this->assertRebuildUnchanged();
        $this->assertDatabaseHas('external_identities', ['external_subject_id' => 'entra-null', 'external_tenant_id' => null]);
    }

    public function test_a_null_tenant_id_is_overwritten_with_the_live_value_and_listed_in_the_dry_run(): void
    {
        $this->bus()->dispatch(new RecordSsoLogin('entra-ow', 'SSO Ow', 'ow@example.com'));
        // キーはあるが null で記録されたイベント(ライブは tenant-A)。キーは欠けていないので、検出器は陰性。
        $payload = $this->payloadOf('user.created_from_sso_login');
        $payload['externalTenantId'] = null;
        DB::table('stored_events')->where('event_class', 'user.created_from_sso_login')->update(['event_properties' => json_encode($payload)]);
        // リリース移行は、旧形式(キーの欠け)が残っている間だけ利用者の段を処理する。null の上書きを確かめるため、キーの欠けた行を1つ足す。
        $this->bus()->dispatch(new RecordSsoLogin('entra-pending', 'SSO Pending', 'pending@example.com'));
        $latest = DB::table('stored_events')->where('event_class', 'user.created_from_sso_login')->orderByDesc('id')->first();
        $pending = json_decode((string) $latest->event_properties, true, 512, JSON_THROW_ON_ERROR);
        unset($pending['externalTenantId']);
        DB::table('stored_events')->where('id', $latest->id)->update(['event_properties' => json_encode($pending)]);
        $this->assertSame(1, (new LegacyUserSettingsDetector)->count());
        $events = $this->storedEvents();

        $this->artisan(self::RELEASE_COMMAND)
            ->assertExitCode(0);
        $this->assertSame($events, $this->storedEvents());

        $this->artisan(self::RELEASE_COMMAND, ['--execute' => true])->assertExitCode(0);

        $this->assertSame('tenant-A', $this->payloadOf('user.created_from_sso_login')['externalTenantId']);
        $this->assertRebuildUnchanged();
    }

    public function test_a_non_null_tenant_id_is_left_unchanged(): void
    {
        $this->bus()->dispatch(new RecordSsoLogin('entra-keep', 'SSO Keep', 'keep@example.com'));
        $payload = $this->payloadOf('user.created_from_sso_login');
        $payload['externalTenantId'] = 'tenant-OLD';
        DB::table('stored_events')->where('event_class', 'user.created_from_sso_login')->update(['event_properties' => json_encode($payload)]);

        $this->artisan(self::RELEASE_COMMAND, ['--execute' => true])->assertExitCode(0);

        $this->assertSame('tenant-OLD', $this->payloadOf('user.created_from_sso_login')['externalTenantId']);
    }

    public function test_it_stops_when_the_live_external_identity_is_missing(): void
    {
        $this->bus()->dispatch(new RecordSsoLogin('entra-gone', 'SSO Gone', 'gone@example.com'));
        $this->stripKeys();
        DB::table('external_identities')->where('external_subject_id', 'entra-gone')->delete();
        $events = $this->storedEvents();

        $this->artisan(self::RELEASE_COMMAND)
            ->assertExitCode(1);
        $this->artisan(self::RELEASE_COMMAND, ['--execute' => true])->assertExitCode(1);

        $this->assertSame($events, $this->storedEvents());
        $this->assertSame([], $this->backupTables());
        $this->assertSame(0, $this->correctionLogCount('user_settings_at_replay'));
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_it_stops_when_the_timezone_cannot_be_restored(): void
    {
        $user = $this->createEventUser('No Row');
        $this->stripKeys();
        // ライブの利用者の行が無く、設定の履歴(更新イベントもライブの設定の行も)からも復元できない。
        Schema::disableForeignKeyConstraints();
        DB::table('users')->where('id', $user->id)->delete();
        Schema::enableForeignKeyConstraints();
        DB::table('system_settings')->delete();
        $events = $this->storedEvents();

        $this->artisan(self::RELEASE_COMMAND, ['--execute' => true])->assertExitCode(1);

        $this->assertSame($events, $this->storedEvents());
        $this->assertSame([], $this->backupTables());
    }

    // ---- 未補正の間の拒否 ----

    // ---- 一括操作の補正とまとめた補正 ----

    /** 一括操作を適用して取り消し、旧コードの状態(対象行のidと取消イベントのidがランダム)にする。 */
    private function legacyBulkOperation(User $admin, User $worker): string
    {
        $this->bus()->dispatch(new CreateDefaultWorkStyle([], $admin->id));
        $workStyleId = (string) DB::table('work_styles')->value('id');
        $entries = array_map(fn (string $date) => [
            'user_id' => $worker->id, 'work_date' => $date, 'work_style_id' => $workStyleId, 'schedule_state' => 'WORK',
        ], ['2026-12-01', '2026-12-02']);
        $operationId = $this->bus()->dispatch(new ApplyCalendarBulkOperation('bulk_edit', ['entries' => $entries], 'skip_existing', 'テスト', $admin->id))->id;
        $this->bus()->dispatch(new RevertCalendarBulkOperation($operationId, $admin->id));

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

        return $operationId;
    }

    /** 一括操作と利用者の両方が旧データのDB。 */
    private function buildBothLegacy(): string
    {
        $admin = $this->createEventAdmin();
        $worker = $this->createEventUser('Bulk Worker');
        $this->bus()->dispatch(new RecordSsoLogin('entra-both', 'SSO Both', 'both@example.com'));
        $operationId = $this->legacyBulkOperation($admin, $worker);
        $this->stripKeys();

        return $operationId;
    }
}
