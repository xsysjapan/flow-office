<?php

namespace Tests\Feature\Attendance;

use App\Console\AdminCommandRegistry;
use App\Models\AdminCommandRun;
use App\Domain\EventSourcing\Rebuild\ReadModelRebuilder;
use App\Models\AttendancePunch;
use App\Models\IntegrationClientType;
use App\Models\IntegrationScopeType;
use App\Models\User;
use App\Services\EventSourcing\ReadModelRebuildRunService;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\EventSourcing\Concerns\BuildsReadModelRebuildFixtures;
use Tests\TestCase;

/**
 * 運用コマンド attendance:backfill-punch-time-specified(過去の打刻イベントに isTimeSpecified を書き込む。
 * 変更セット 20261224-punch-time-specified 決定3・11)のシナリオテスト。
 *
 * 旧形式(isTimeSpecifiedの無いイベント)の打刻を作り、次を確かめる:
 * - 訂正は true。source=web の記録は punchedAt の秒以下が全て0なら true、0でなければ false(ミリ秒を含む)。
 * - 端末・integration の押した時刻は false。旧い自由記述の source(mobile)は推測せず null のまま。
 * - 試し実行は何も変えない。本実行はバックアップ表と補正ログを残し、作り直しの後も同じ結果になる。
 * - 訂正行の actor_user_id は、旧Projectorで空だったものが訂正した利用者で埋まる(それ以外の列は変わらない)。
 * - 2回目は対象なし(冪等)。判定できない punchedAt の形式があれば止めて何も書かない。
 * 実際に全テーブルを空にして再生するので DatabaseMigrations を使う。
 */
class BackfillAttendancePunchTimeSpecifiedCommandTest extends TestCase
{
    use BuildsReadModelRebuildFixtures;
    use DatabaseMigrations;

    private const COMMAND = 'attendance:backfill-punch-time-specified';

    private const WORK_DATE = '2026-07-09';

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
        Carbon::setTestNow(Carbon::parse(self::WORK_DATE.'T12:00:00+09:00'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        $this->clearRebuildHeartbeat();
        parent::tearDown();
    }

    /** Web(POST /attendance-punches)で1件記録し、その行IDを返す。 */
    private function webPunch(User $user, string $punchedAt, string $punchType = 'clock_in'): string
    {
        $this->actingAsEventUser($user)->postJson('/api/attendance-punches', [
            'work_date' => self::WORK_DATE, 'punch_type' => $punchType, 'punched_at' => $punchedAt,
        ])->assertSuccessful();

        return (string) AttendancePunch::query()->where('user_id', $user->id)->value('id');
    }

    /**
     * 旧形式の打刻を作る。
     * - A: Web で 09:00:00 に記録し、08:50:00 に訂正する → 元の行(web・0秒)は true、訂正後の行(corrected)は true。
     * - B: 連携(MCP)の出勤ボタン → source=integration:mcp_client → false。
     * - C: 旧 store で device:nfc_reader と申告された行 → false。
     * - D: 旧 store で mobile と申告された行(端末経路では書かれていない値) → null のまま。
     * - E: Web で 13:00:01 → 秒ありで false。F: Web で 13:00:00.250 → ミリ秒があるので false。G: Web で 14:00:00 → 0秒で true。
     * 最後に isTimeSpecified を全イベントから取り除き、作り直す(旧イベントの形で再生した状態)。
     * A の訂正行の actor_user_id は、旧Projectorが入れなかった状態(null)に戻す。
     *
     * @return array<string, string> 行ID・利用者IDのキー
     */
    private function buildLegacyWorld(): array
    {
        $a = $this->createEventUser('Punch A');
        $aOriginal = $this->webPunch($a, self::WORK_DATE.'T09:00:00+09:00');
        // 理由を省略した訂正(reason は任意)。作り直しでも null のまま一致する。
        $this->actingAsEventUser($a)->putJson("/api/attendance-punches/{$aOriginal}", [
            'punch_type' => 'clock_in', 'punched_at' => self::WORK_DATE.'T08:50:00+09:00',
        ])->assertSuccessful();
        $aCorrected = (string) AttendancePunch::query()->where('user_id', $a->id)->where('status', 'active')->value('id');

        $b = $this->createEventUser('Punch B');
        $created = $this->actingAsEventUser($b)->postJson('/api/users/me/integrations', [
            'client_type' => IntegrationClientType::MCP_CLIENT,
            'client_name' => '打刻連携',
            'purpose' => '打刻',
            'scopes' => [IntegrationScopeType::ATTENDANCE_SELF_CLOCK],
        ])->assertCreated();
        $this->app['auth']->forgetGuards();
        $this->flushHeaders()->withToken((string) $created->json('token'))->postJson('/api/attendance/clock-in')->assertSuccessful();
        $bPunch = (string) AttendancePunch::query()->where('user_id', $b->id)->value('id');

        $c = $this->createEventUser('Punch C');
        $cPunch = $this->webPunch($c, self::WORK_DATE.'T10:00:00+09:00');
        $this->setRecordedField($cPunch, 'source', 'device:nfc_reader');

        $d = $this->createEventUser('Punch D');
        $dPunch = $this->webPunch($d, self::WORK_DATE.'T11:00:00+09:00');
        $this->setRecordedField($dPunch, 'source', 'mobile');

        $e = $this->createEventUser('Punch E');
        $ePunch = $this->webPunch($e, self::WORK_DATE.'T13:00:00+09:00');
        $this->setRecordedField($ePunch, 'punchedAt', self::WORK_DATE.'T13:00:01+09:00');

        $f = $this->createEventUser('Punch F');
        $fPunch = $this->webPunch($f, self::WORK_DATE.'T13:30:00+09:00');
        $this->setRecordedField($fPunch, 'punchedAt', self::WORK_DATE.'T13:30:00.250+09:00');

        $g = $this->createEventUser('Punch G');
        $gPunch = $this->webPunch($g, self::WORK_DATE.'T14:00:00+09:00');

        $h = $this->createEventUser('Punch H');
        $hPunch = $this->webPunch($h, self::WORK_DATE.'T15:00:00+09:00');
        $this->setRecordedField($hPunch, 'source', 'system');

        // 旧形式: isTimeSpecified の無いイベントで作り直す。
        $this->app['auth']->forgetGuards();
        foreach (DB::table('stored_events')->whereIn('event_class', ['attendance_punch.recorded', 'attendance_punch.corrected'])->get() as $row) {
            $properties = json_decode((string) $row->event_properties, true);
            unset($properties['isTimeSpecified']);
            DB::table('stored_events')->where('id', $row->id)->update(['event_properties' => json_encode($properties, JSON_UNESCAPED_UNICODE)]);
        }
        (new ReadModelRebuilder)->rebuild(false);
        // 旧Projectorは訂正行の actor_user_id を入れていなかった状態を再現する。
        DB::table('attendance_punches')->where('id', $aCorrected)->update(['actor_user_id' => null]);

        return [
            'a' => $a->id,
            'a_original' => $aOriginal,
            'a_corrected' => $aCorrected,
            'b' => $bPunch,
            'c' => $cPunch,
            'd' => $dPunch,
            'e' => $ePunch,
            'f' => $fPunch,
            'g' => $gPunch,
            'h' => $hPunch,
        ];
    }

    /** 記録イベント(recorded)の項目を書き換える(旧コードで書かれた値の再現)。 */
    private function setRecordedField(string $punchId, string $key, string $value): void
    {
        $row = DB::table('stored_events')->where('event_class', 'attendance_punch.recorded')->where('aggregate_uuid', $punchId)->first();
        $properties = json_decode((string) $row->event_properties, true);
        $properties[$key] = $value;
        DB::table('stored_events')->where('id', $row->id)->update(['event_properties' => json_encode($properties, JSON_UNESCAPED_UNICODE)]);
    }

    /** @return array<string, bool|null> 打刻の行ID => is_time_specified */
    private function flags(): array
    {
        return DB::table('attendance_punches')->orderBy('id')->pluck('is_time_specified', 'id')
            ->map(fn ($value) => $value === null ? null : (bool) $value)
            ->all();
    }

    /** @return array{events: string, punches: string} イベントと打刻の行の内容の指紋 */
    private function fingerprint(): array
    {
        return [
            'events' => md5(json_encode(DB::table('stored_events')->orderBy('id')->get(['id', 'event_class', 'event_properties'])->all())),
            'punches' => md5(json_encode(DB::table('attendance_punches')->orderBy('id')->get()->all())),
        ];
    }

    /**
     * 実行のたびに時刻を進めてから呼ぶ(旧形式の作り直しから本実行までの間に時刻が進むのが普通。
     * 作り直しで created_at・updated_at が現在時刻になっても検証が通ることを確かめる)。
     *
     * @return array{int, string}
     */
    private function runCommand(bool $execute): array
    {
        Carbon::setTestNow(Carbon::now()->addMinutes(5));
        $code = Artisan::call(self::COMMAND, $execute ? ['--execute' => true] : []);

        return [$code, Artisan::output()];
    }

    private function backupTables(): array
    {
        return array_values(array_map(
            fn ($t) => $t->name,
            DB::select("SELECT name FROM sqlite_master WHERE type='table' AND name LIKE 'stored_events_backup_punch_time_%'"),
        ));
    }

    public function test_the_command_is_an_admin_executable_maintenance_command(): void
    {
        $this->assertNotNull(app(AdminCommandRegistry::class)->find(self::COMMAND));
        $this->assertContains(self::COMMAND, ReadModelRebuildRunService::MAINTENANCE_COMMANDS);
    }

    /**
     * 打刻以外のReadModel(連携)を、イベントと食い違う値にする(作り直しで、イベントどおりの値に戻る)。
     *
     * @return string 連携の行ID
     */
    private function driftIntegrationStatus(): string
    {
        $id = (string) DB::table('application_integrations')->value('id');
        DB::table('application_integrations')->where('id', $id)->update(['status' => 'drift-secret-value']);

        return $id;
    }

    public function test_a_change_to_another_table_during_the_rebuild_stops_the_command_and_names_the_row_and_column(): void
    {
        $this->buildLegacyWorld();
        $integrationId = $this->driftIntegrationStatus();
        $before = $this->fingerprint()['punches'];

        [$code, $output] = $this->runCommand(true);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('書き込めませんでした', $output);
        $this->assertStringContainsString('作り直しは戻しています', $output);
        // 診断: 変わったテーブル・行ID・違った列の名前が出る。値(drift-secret-value)は出ない。
        $this->assertStringContainsString("診断: application_integrations: 内容が違う行 1件(id: {$integrationId})、違った列: status", $output);
        $this->assertStringNotContainsString('drift-secret-value', $output);
        // 実行の記録にも残る。
        $run = AdminCommandRun::query()->where('command_name', self::COMMAND)->orderByDesc('id')->first();
        $this->assertStringContainsString("application_integrations: 内容が違う行 1件(id: {$integrationId})、違った列: status", (string) $run->error_message);
        $this->assertStringNotContainsString('drift-secret-value', (string) $run->error_message);
        // 作り直し(is_time_specified・actor_user_id の書き込み)は戻り、打刻は実行前のまま。連携はずれたままで戻っている。
        $this->assertSame($before, $this->fingerprint()['punches']);
        $this->assertSame([null], array_values(array_unique(array_values($this->flags()))));
        $this->assertSame('drift-secret-value', DB::table('application_integrations')->where('id', $integrationId)->value('status'));
    }

    public function test_a_dry_run_warns_and_names_the_row_and_column_of_another_table_that_would_change(): void
    {
        $this->buildLegacyWorld();
        $integrationId = $this->driftIntegrationStatus();
        $before = $this->fingerprint();

        [$code, $output] = $this->runCommand(false);

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('本実行すると、打刻以外のテーブルが変わるため止まります。', $output);
        $this->assertStringContainsString("application_integrations: 内容が違う行 1件(id: {$integrationId})、違った列: status", $output);
        $this->assertStringNotContainsString('drift-secret-value', $output);
        // 試し実行は何も残さない。
        $this->assertSame($before, $this->fingerprint());
        $this->assertSame([], $this->backupTables());
        $this->assertSame('drift-secret-value', DB::table('application_integrations')->where('id', $integrationId)->value('status'));
    }

    public function test_a_dry_run_of_a_mismatch_also_names_the_other_table_that_would_change(): void
    {
        $this->buildRewrittenButUnverifiedWorld();
        $integrationId = $this->driftIntegrationStatus();
        $before = $this->fingerprint();

        [$code, $output] = $this->runCommand(false);

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('ReadModelがイベントと食い違っています。--execute で作り直します', $output);
        $this->assertStringContainsString('本実行すると、打刻以外のテーブルが変わるため止まります。', $output);
        $this->assertStringContainsString("application_integrations: 内容が違う行 1件(id: {$integrationId})、違った列: status", $output);
        $this->assertStringNotContainsString('drift-secret-value', $output);
        $this->assertSame($before, $this->fingerprint());
        $this->assertCount(1, $this->backupTables());
    }

    public function test_the_command_does_not_start_while_a_rebuild_is_running(): void
    {
        $this->buildLegacyWorld();
        $before = $this->fingerprint();
        $this->assertNotNull(app(ReadModelRebuildRunService::class)->startDirectRun(false));

        [$code, $output] = $this->runCommand(true);

        $this->assertSame(1, $code);
        $this->assertStringContainsString(ReadModelRebuildRunService::REBUILD_ACTIVE_MESSAGE, $output);
        $this->assertSame($before, $this->fingerprint());
        $this->assertSame(0, AdminCommandRun::query()->where('command_name', self::COMMAND)->count());
        $this->assertSame([], $this->backupTables());
    }

    public function test_the_legacy_events_rebuild_to_null_for_every_punch(): void
    {
        $this->buildLegacyWorld();

        $this->assertSame([], array_values(array_filter($this->flags(), fn ($v) => $v !== null)));
    }

    public function test_the_dry_run_prints_the_plan_by_source_and_seconds_and_changes_nothing(): void
    {
        $this->buildLegacyWorld();
        $before = $this->fingerprint();

        [$code, $output] = $this->runCommand(false);

        $this->assertSame(0, $code);
        $this->assertStringContainsString('試し実行', $output);
        // web の記録: 0秒は A(元の行)と G の2件、秒ありは E と F の2件。
        $this->assertStringContainsString('web の記録で秒0の件数: 2 件(秒ありの件数: 2 件)', $output);
        $this->assertStringContainsString('入力元(source)', $output);
        // 打刻以外のテーブルは変わらないので、警告と診断は出ない。
        $this->assertStringNotContainsString('本実行すると', $output);
        $this->assertSame($before, $this->fingerprint());
        $this->assertSame([], $this->backupTables());
    }

    public function test_the_execution_judges_web_records_by_their_seconds_and_sets_the_other_rules(): void
    {
        $ids = $this->buildLegacyWorld();

        [$code, $output] = $this->runCommand(true);

        $this->assertSame(0, $code, $output);
        $this->assertLegacyWorldFlags($ids);

        // 補正ログに修正前の内容を残す(書き換えた8件)。
        $this->assertSame(8, DB::table('stored_event_corrections')->where('correction_key', 'punch-time-specified-20261224')->count());
        $this->assertCount(1, $this->backupTables());
    }

    /**
     * 書き換え済みのイベントに対して作り直しの検証が失敗した後の状態を模擬する: イベントは書き換え済み、
     * ReadModel(打刻)は作り直し前のまま(is_time_specified は NULL、訂正行の actor_user_id は空)。
     *
     * @return array<string, string|bool|null> buildLegacyWorld と同じ
     */
    private function buildRewrittenButUnverifiedWorld(): array
    {
        $ids = $this->buildLegacyWorld();
        [$code, $output] = $this->runCommand(true);
        $this->assertSame(0, $code, $output);
        DB::table('attendance_punches')->update(['is_time_specified' => null]);
        DB::table('attendance_punches')->where('id', $ids['a_corrected'])->update(['actor_user_id' => null]);

        return $ids;
    }

    /** @param  array<string, string|null>  $ids  buildLegacyWorld の結果 */
    private function assertLegacyWorldFlags(array $ids): void
    {
        $flags = $this->flags();
        $this->assertTrue($flags[$ids['a_original']], 'web の 09:00:00 は秒0なので true');
        $this->assertTrue($flags[$ids['a_corrected']], '訂正は常に true');
        $this->assertFalse($flags[$ids['b']], '連携は押した時刻で false');
        $this->assertFalse($flags[$ids['c']], '端末は押した時刻で false');
        $this->assertNull($flags[$ids['d']], '旧い自由記述の source は推測せず null のまま');
        $this->assertFalse($flags[$ids['e']], 'web の 13:00:01 は秒ありなので false');
        $this->assertFalse($flags[$ids['f']], 'web の 13:30:00.250 はミリ秒があるので false');
        $this->assertTrue($flags[$ids['g']], 'web の 14:00:00 は秒0なので true');
        $this->assertFalse($flags[$ids['h']], 'system(自動処理)は押した時刻で false');
    }

    public function test_the_execution_succeeds_when_the_clock_has_moved_a_day_since_the_legacy_rebuild(): void
    {
        $ids = $this->buildLegacyWorld();
        Carbon::setTestNow(Carbon::now()->addDay());

        [$code, $output] = $this->runCommand(true);

        $this->assertSame(0, $code, $output);
        $this->assertStringNotContainsString('作り直しで', $output);
        $this->assertLegacyWorldFlags($ids);
    }

    public function test_a_rerun_after_a_failed_verification_repairs_the_readmodel_from_the_rewritten_events(): void
    {
        $ids = $this->buildRewrittenButUnverifiedWorld();
        $eventsAfterRewrite = $this->fingerprint()['events'];

        [$code, $output] = $this->runCommand(true);

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('書き換えず', $output);
        $this->assertLegacyWorldFlags($ids);
        $this->assertSame($ids['a'], AttendancePunch::query()->find($ids['a_corrected'])->actor_user_id);
        $this->assertSame($eventsAfterRewrite, $this->fingerprint()['events'], '書き換えは行わない');
        $this->assertCount(1, $this->backupTables(), 'バックアップ表は増やさない');

        $after = $this->fingerprint();
        [$code, $output] = $this->runCommand(true);

        $this->assertSame(0, $code);
        $this->assertStringContainsString('対象なし', $output);
        $this->assertSame($after, $this->fingerprint());
    }

    public function test_a_dry_run_only_reports_a_readmodel_that_disagrees_with_the_events(): void
    {
        $this->buildRewrittenButUnverifiedWorld();
        $before = $this->fingerprint();

        [$code, $output] = $this->runCommand(false);

        $this->assertSame(0, $code);
        $this->assertStringContainsString('ReadModelがイベントと食い違っています。--execute で作り直します', $output);
        $this->assertSame($before, $this->fingerprint());
        $this->assertCount(1, $this->backupTables());
    }

    public function test_the_corrected_row_gets_the_correcting_user_as_actor_and_a_rebuild_gives_the_same_result(): void
    {
        $ids = $this->buildLegacyWorld();
        $this->assertNull(AttendancePunch::query()->find($ids['a_corrected'])->actor_user_id);

        [$code, $output] = $this->runCommand(true);

        $this->assertSame(0, $code, $output);
        $this->assertSame($ids['a'], AttendancePunch::query()->find($ids['a_corrected'])->actor_user_id);

        $after = $this->flags();
        (new ReadModelRebuilder)->rebuild(false);
        $this->assertSame($after, $this->flags());
        $this->assertSame($ids['a'], AttendancePunch::query()->find($ids['a_corrected'])->actor_user_id);
    }

    public function test_running_it_again_changes_nothing(): void
    {
        $this->buildLegacyWorld();
        $this->runCommand(true);
        $after = $this->fingerprint();

        [$code, $output] = $this->runCommand(true);

        $this->assertSame(0, $code);
        $this->assertStringContainsString('対象なし', $output);
        $this->assertSame($after, $this->fingerprint());
        $this->assertCount(1, $this->backupTables());
    }

    public function test_a_web_record_whose_time_cannot_be_read_stops_the_command_and_writes_nothing(): void
    {
        $ids = $this->buildLegacyWorld();
        // 日付と時刻の区切りが T でない値は判定できない(止める)。
        $this->setRecordedField($ids['e'], 'punchedAt', '2026-07-09 13:00:00');
        $before = $this->fingerprint();

        [$code, $output] = $this->runCommand(true);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('問題があるため止めました', $output);
        $this->assertSame($before, $this->fingerprint());
        $this->assertSame([], $this->backupTables());
    }

    /**
     * 本番と同じ形を作る: 打刻 P を訂正し(訂正イベント C が作る打刻 X)、X の記録(訂正のあとに付いた、
     * source=legacy_migration・actor 空・同じ利用者/種別/日時の記録)を付ける。旧形式(isTimeSpecified の無い)で作り直す。
     *
     * @return array{user: string, original: string, corrected: string, correction_event: int, original_event: int, dup_event: int}
     */
    private function buildDuplicateWorld(): array
    {
        $user = $this->createEventUser('Dup User');
        $originalPunch = $this->webPunch($user, self::WORK_DATE.'T09:00:00+09:00');
        $originalEvent = (int) DB::table('stored_events')->where('event_class', 'attendance_punch.recorded')->where('aggregate_uuid', $originalPunch)->value('id');
        $this->actingAsEventUser($user)->putJson("/api/attendance-punches/{$originalPunch}", [
            'punch_type' => 'clock_in', 'punched_at' => self::WORK_DATE.'T08:50:00+09:00',
        ])->assertSuccessful();
        $corrected = (string) AttendancePunch::query()->where('user_id', $user->id)->where('status', 'active')->value('id');
        $correctionEvent = (int) DB::table('stored_events')->where('event_class', 'attendance_punch.corrected')->value('id');

        $correction = json_decode((string) DB::table('stored_events')->where('id', $correctionEvent)->value('event_properties'), true);
        $originalRow = (array) DB::table('stored_events')->where('id', $originalEvent)->first();
        $payload = array_merge(json_decode((string) $originalRow['event_properties'], true), [
            'workDate' => $correction['workDate'],
            'punchType' => $correction['punchType'],
            'punchedAt' => $correction['punchedAt'],
            'userId' => $correction['userId'],
            'source' => 'legacy_migration',
            'actorUserId' => null,
        ]);
        unset($payload['isTimeSpecified']);
        $dupEvent = $this->insertRecordedCopy($originalRow, $corrected, 1, $payload);

        $this->app['auth']->forgetGuards();
        foreach (DB::table('stored_events')->whereIn('event_class', ['attendance_punch.recorded', 'attendance_punch.corrected'])->get() as $row) {
            $properties = json_decode((string) $row->event_properties, true);
            unset($properties['isTimeSpecified']);
            DB::table('stored_events')->where('id', $row->id)->update(['event_properties' => json_encode($properties, JSON_UNESCAPED_UNICODE)]);
        }
        (new ReadModelRebuilder)->rebuild(false);

        return [
            'user' => $user->id,
            'original' => $originalPunch,
            'corrected' => $corrected,
            'correction_event' => $correctionEvent,
            'original_event' => $originalEvent,
            'dup_event' => $dupEvent,
        ];
    }

    /**
     * stored_events に、行の複写を1件追記する(payload と版を指定する。テストの前提作り専用)。
     *
     * @param  array<string, mixed>  $row  複写元の行(id を含まない)
     * @param  array<string, mixed>  $payload
     */
    private function insertRecordedCopy(array $row, string $punchId, int $version, array $payload): int
    {
        unset($row['id']);
        // 再生の集約は meta_data の aggregate-root-uuid で決まる(複写元の集約を引き継がない)。
        $meta = json_decode((string) $row['meta_data'], true) ?? [];
        unset($meta['stored-event-id']);
        $meta['aggregate-root-uuid'] = $punchId;
        $meta['aggregate-root-version'] = $version;
        $row['meta_data'] = json_encode($meta, JSON_UNESCAPED_UNICODE);
        $row['aggregate_uuid'] = $punchId;
        $row['aggregate_version'] = $version;
        $row['event_properties'] = json_encode($payload, JSON_UNESCAPED_UNICODE);

        return (int) DB::table('stored_events')->insertGetId($row);
    }

    /** 作り直しの中(全Projectorの再生の後・戻す前)に、打刻の行を書き換える/消す差し替え(検査の分岐を確かめるため)。 */
    private function tamperPunchDuringRebuild(\Closure $tamper): void
    {
        $this->app->instance(ReadModelRebuilder::class, new class($tamper) extends ReadModelRebuilder
        {
            public function __construct(private readonly \Closure $tamper) {}

            public function rebuild(bool $dryRun, ?float $startedAt = null, ?callable $inspect = null): array
            {
                return parent::rebuild($dryRun, $startedAt, function (array $changedTables) use ($inspect): void {
                    ($this->tamper)();
                    if ($inspect !== null) {
                        $inspect($changedTables);
                    }
                });
            }
        });
    }

    public function test_a_recorded_duplicate_after_a_correction_is_removed_by_the_execution_and_kept_in_the_backup_and_the_log(): void
    {
        $world = $this->buildDuplicateWorld();
        $eventsBefore = DB::table('stored_events')->count();

        [$code, $output] = $this->runCommand(false);

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('重複して記録された打刻のイベント(取り除く): 1 件', $output);
        // 試し実行は何も変えない。
        $this->assertNotNull(DB::table('stored_events')->where('id', $world['dup_event'])->first());
        $this->assertSame($eventsBefore, DB::table('stored_events')->count());
        $this->assertSame([], $this->backupTables());

        [$code, $output] = $this->runCommand(true);

        $this->assertSame(0, $code, $output);
        $this->assertNull(DB::table('stored_events')->where('id', $world['dup_event'])->first());
        // 訂正と、訂正前の元の記録は残る。
        $this->assertNotNull(DB::table('stored_events')->where('id', $world['original_event'])->first());
        $this->assertNotNull(DB::table('stored_events')->where('id', $world['correction_event'])->first());
        $this->assertSame($eventsBefore - 1, DB::table('stored_events')->count());

        // バックアップ表と補正ログに、取り除いた記録が残る。
        $backups = $this->backupTables();
        $this->assertCount(1, $backups);
        $this->assertTrue(DB::table($backups[0])->where('id', $world['dup_event'])->exists());
        $log = DB::table('stored_event_corrections')->where('stored_event_id', $world['dup_event'])->first();
        $this->assertSame('punch-time-specified-20261224', $log->correction_key);
        $this->assertSame('delete', $log->operation);
        $this->assertSame($backups[0], $log->backup_table);
        $this->assertNull($log->after_event_properties);
        $this->assertSame($world['corrected'], $log->aggregate_uuid);
    }

    public function test_after_the_removal_the_corrected_row_has_the_correcting_user_web_source_and_time_specified(): void
    {
        $world = $this->buildDuplicateWorld();
        $this->assertNull(AttendancePunch::query()->find($world['corrected'])->actor_user_id);

        [$code, $output] = $this->runCommand(true);

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('過去の打刻イベントに isTimeSpecified を書き込み', $output);
        $row = AttendancePunch::query()->find($world['corrected']);
        $this->assertSame($world['user'], $row->actor_user_id);
        $this->assertSame('web', $row->source);
        $this->assertTrue((bool) $row->is_time_specified);
        $this->assertSame('active', $row->status);
        $this->assertTrue((bool) json_decode((string) DB::table('stored_events')->where('id', $world['correction_event'])->value('event_properties'), true)['isTimeSpecified']);

        // 作り直しても同じ結果になる。
        $after = $this->flags();
        (new ReadModelRebuilder)->rebuild(false);
        $this->assertSame($after, $this->flags());
        $this->assertSame($world['user'], AttendancePunch::query()->find($world['corrected'])->actor_user_id);
    }

    public function test_a_recorded_duplicate_whose_content_differs_stops_the_command_and_names_the_ids(): void
    {
        $world = $this->buildDuplicateWorld();
        $this->setRecordedField($world['corrected'], 'punchedAt', self::WORK_DATE.'T08:55:00+09:00');
        $before = $this->fingerprint();

        [$code, $output] = $this->runCommand(true);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('問題があるため止めました', $output);
        $this->assertStringContainsString("stored_events.id={$world['dup_event']} の記録(打刻 {$world['corrected']})", $output);
        $this->assertStringContainsString('打刻日時が訂正後の値と違います', $output);
        $this->assertSame($before, $this->fingerprint());
        $this->assertSame([], $this->backupTables());
    }

    public function test_a_recorded_duplicate_with_another_event_on_the_same_punch_stops_the_command(): void
    {
        $world = $this->buildDuplicateWorld();
        $dup = (array) DB::table('stored_events')->where('id', $world['dup_event'])->first();
        // 同じ打刻に、版2の別の記録をもう1件付ける(他のイベントがある)。
        $this->insertRecordedCopy($dup, $world['corrected'], 2, json_decode((string) $dup['event_properties'], true));
        $before = $this->fingerprint();

        [$code, $output] = $this->runCommand(true);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('問題があるため止めました', $output);
        $this->assertStringContainsString('同じ打刻のイベントが他にも1件あります', $output);
        $this->assertSame($before, $this->fingerprint());
        $this->assertSame([], $this->backupTables());
    }

    public function test_running_it_again_after_the_removal_is_nothing_to_do(): void
    {
        $this->buildDuplicateWorld();
        $this->runCommand(true);
        $after = $this->fingerprint();

        [$code, $output] = $this->runCommand(true);

        $this->assertSame(0, $code);
        $this->assertStringContainsString('対象なし', $output);
        $this->assertSame($after, $this->fingerprint());
        $this->assertCount(1, $this->backupTables());
    }

    public function test_a_dry_run_warns_when_the_actor_after_the_rebuild_would_differ_and_changes_nothing(): void
    {
        $world = $this->buildDuplicateWorld();
        $corrected = $world['corrected'];
        $this->tamperPunchDuringRebuild(fn () => DB::table('attendance_punches')->where('id', $corrected)->update(['actor_user_id' => 'wrong-user']));
        $before = $this->fingerprint();

        [$code, $output] = $this->runCommand(false);

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('本実行すると、操作した利用者が想定と違う打刻があるため止まります。', $output);
        $this->assertStringContainsString("打刻 {$corrected}: actor_user_id の期待 {$world['user']}、実際 wrong-user", $output);
        $this->assertSame($before, $this->fingerprint());
        $this->assertSame([], $this->backupTables());
    }

    public function test_the_execution_stops_with_the_missing_row_message_when_the_corrected_punch_is_gone_after_the_rebuild(): void
    {
        $world = $this->buildDuplicateWorld();
        $corrected = $world['corrected'];
        $this->tamperPunchDuringRebuild(fn () => DB::table('attendance_punches')->where('id', $corrected)->delete());

        [$code, $output] = $this->runCommand(true);

        $this->assertSame(1, $code);
        $this->assertStringContainsString("打刻 {$corrected} が作り直し後に見つかりません", $output);
        $this->assertStringContainsString('作り直しは戻しています', $output);
    }

    public function test_the_execution_stops_with_the_expected_and_actual_actor_when_the_corrected_punch_has_another_user(): void
    {
        $world = $this->buildDuplicateWorld();
        $corrected = $world['corrected'];
        $this->tamperPunchDuringRebuild(fn () => DB::table('attendance_punches')->where('id', $corrected)->update(['actor_user_id' => 'wrong-user']));

        [$code, $output] = $this->runCommand(true);

        $this->assertSame(1, $code);
        $this->assertStringContainsString("打刻 {$corrected} の actor_user_id が想定と違います(期待: {$world['user']}、実際: wrong-user)", $output);
        $this->assertStringContainsString('作り直しは戻しています', $output);
    }
}
