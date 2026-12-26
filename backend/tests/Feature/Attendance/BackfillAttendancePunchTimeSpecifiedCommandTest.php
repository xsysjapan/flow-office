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
}
