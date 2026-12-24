<?php

namespace Tests\Feature\Attendance;

use App\Console\AdminCommandRegistry;
use App\Domain\EventSourcing\Rebuild\ReadModelRebuilder;
use App\Models\AttendancePunch;
use App\Models\IntegrationClientType;
use App\Models\IntegrationScopeType;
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
 * 変更セット 20261224-punch-time-specified 決定3)のシナリオテスト。
 *
 * 旧形式(isTimeSpecifiedの無いイベント)の打刻を作り、次を確かめる:
 * - 訂正は true、端末・integration の押した時刻は false、web(判別できない)と旧い自由記述の source は null のまま。
 * - 試し実行は何も変えない。本実行はバックアップ表と補正ログを残し、作り直しの後も同じ結果になる。
 * - 2回目は対象なし(冪等)。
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

    /**
     * 旧形式の打刻を作る。
     * - A: Web(store・source=web)で記録し、訂正する → 元の行(recorded・web)は null、訂正後の行(corrected)は true になる。
     * - B: 連携(MCP)の出勤ボタン → source=integration:mcp_client → false。
     * - C: 旧 store で device:nfc_reader と申告された行(端末経路の値として扱う) → false。
     * - D: 旧 store で mobile と申告された行(端末経路では書かれていない値) → null のまま。
     * 最後に isTimeSpecified を全イベントから取り除き、作り直す(旧イベントの形で再生した状態)。
     *
     * @return array{a_original: string, a_corrected: string, b: string, c: string, d: string}
     */
    private function buildLegacyWorld(): array
    {
        $a = $this->createEventUser('Punch A');
        $this->actingAsEventUser($a)->postJson('/api/attendance-punches', [
            'work_date' => self::WORK_DATE, 'punch_type' => 'clock_in', 'punched_at' => self::WORK_DATE.'T09:00:00+09:00',
        ])->assertSuccessful();
        $aOriginal = (string) AttendancePunch::query()->where('user_id', $a->id)->value('id');
        $this->actingAsEventUser($a)->putJson("/api/attendance-punches/{$aOriginal}", [
            'punch_type' => 'clock_in', 'punched_at' => self::WORK_DATE.'T08:50:00+09:00', 'reason' => '時刻の誤り',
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
        $this->actingAsEventUser($c)->postJson('/api/attendance-punches', [
            'work_date' => self::WORK_DATE, 'punch_type' => 'clock_in', 'punched_at' => self::WORK_DATE.'T10:00:00+09:00',
        ])->assertSuccessful();
        $cPunch = (string) AttendancePunch::query()->where('user_id', $c->id)->value('id');
        $this->setRecordedSource($cPunch, 'device:nfc_reader');

        $d = $this->createEventUser('Punch D');
        $this->actingAsEventUser($d)->postJson('/api/attendance-punches', [
            'work_date' => self::WORK_DATE, 'punch_type' => 'clock_in', 'punched_at' => self::WORK_DATE.'T11:00:00+09:00',
        ])->assertSuccessful();
        $dPunch = (string) AttendancePunch::query()->where('user_id', $d->id)->value('id');
        $this->setRecordedSource($dPunch, 'mobile');

        // 旧形式: isTimeSpecified の無いイベントで作り直す。
        $this->app['auth']->forgetGuards();
        foreach (DB::table('stored_events')->whereIn('event_class', ['attendance_punch.recorded', 'attendance_punch.corrected'])->get() as $row) {
            $properties = json_decode((string) $row->event_properties, true);
            unset($properties['isTimeSpecified']);
            DB::table('stored_events')->where('id', $row->id)->update(['event_properties' => json_encode($properties, JSON_UNESCAPED_UNICODE)]);
        }
        (new ReadModelRebuilder)->rebuild(false);

        return ['a_original' => $aOriginal, 'a_corrected' => $aCorrected, 'b' => $bPunch, 'c' => $cPunch, 'd' => $dPunch];
    }

    /** 記録イベント(recorded)のsourceを旧い値に書き換える(旧コードで書かれた行の再現)。 */
    private function setRecordedSource(string $punchId, string $source): void
    {
        $row = DB::table('stored_events')->where('event_class', 'attendance_punch.recorded')->where('aggregate_uuid', $punchId)->first();
        $properties = json_decode((string) $row->event_properties, true);
        $properties['source'] = $source;
        DB::table('stored_events')->where('id', $row->id)->update(['event_properties' => json_encode($properties, JSON_UNESCAPED_UNICODE)]);
    }

    /** @return array<string, mixed> 打刻の行ID => is_time_specified */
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

    /** @return array{int, string} */
    private function runCommand(bool $execute): array
    {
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

    public function test_the_legacy_events_rebuild_to_null_for_every_punch(): void
    {
        $this->buildLegacyWorld();

        $this->assertSame([], array_values(array_filter($this->flags(), fn ($v) => $v !== null)));
    }

    public function test_the_dry_run_prints_the_plan_and_changes_nothing(): void
    {
        $this->buildLegacyWorld();
        $before = $this->fingerprint();

        [$code, $output] = $this->runCommand(false);

        $this->assertSame(0, $code);
        $this->assertStringContainsString('試し実行', $output);
        $this->assertSame($before, $this->fingerprint());
        $this->assertSame([], $this->backupTables());
    }

    public function test_the_execution_sets_the_flags_by_the_rules_and_a_later_rebuild_gives_the_same_result(): void
    {
        $ids = $this->buildLegacyWorld();

        [$code, $output] = $this->runCommand(true);

        $this->assertSame(0, $code, $output);
        $flags = $this->flags();
        $this->assertTrue($flags[$ids['a_corrected']]);
        $this->assertNull($flags[$ids['a_original']], '元の行は訂正前の内容(source=web・判別できない)のまま null');
        $this->assertFalse($flags[$ids['b']]);
        $this->assertFalse($flags[$ids['c']]);
        $this->assertNull($flags[$ids['d']], '旧い自由記述の source は推測せず null のまま');

        // 補正ログに修正前の内容を残す(訂正・端末・連携の3件)。
        $this->assertSame(3, DB::table('stored_event_corrections')->where('correction_key', 'punch-time-specified-20261224')->count());
        $this->assertCount(1, $this->backupTables());

        $after = $this->flags();
        (new ReadModelRebuilder)->rebuild(false);
        $this->assertSame($after, $this->flags());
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

    public function test_the_web_recorded_events_are_never_rewritten(): void
    {
        $ids = $this->buildLegacyWorld();
        $webEventBefore = DB::table('stored_events')
            ->where('event_class', 'attendance_punch.recorded')
            ->where('aggregate_uuid', $ids['a_original'])
            ->value('event_properties');

        $this->runCommand(true);

        $this->assertSame($webEventBefore, DB::table('stored_events')
            ->where('event_class', 'attendance_punch.recorded')
            ->where('aggregate_uuid', $ids['a_original'])
            ->value('event_properties'));
        $this->assertFalse(Arr::has(json_decode((string) $webEventBefore, true), 'isTimeSpecified'));
    }
}
