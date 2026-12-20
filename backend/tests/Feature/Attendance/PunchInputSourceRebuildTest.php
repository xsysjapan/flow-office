<?php

namespace Tests\Feature\Attendance;

use App\Domain\EventSourcing\Rebuild\EventRestorabilityChecker;
use App\Domain\EventSourcing\Rebuild\ReadModelRebuilder;
use App\Models\IntegrationClientType;
use App\Models\IntegrationScopeType;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\Feature\EventSourcing\Concerns\BuildsReadModelRebuildFixtures;
use Tests\TestCase;

/**
 * 打刻の入力元・integrationIdを含むイベントから、attendance_punchesを作り直せること(ReadModelの再生成)。
 * integrationIdを持たない過去のイベントは復元でき、integration_idはnullとして再生成されること。
 * 実際に全テーブルを空にして再生するので DatabaseMigrations を使う(ReadModelRebuilderTest と同じ形)。
 */
class PunchInputSourceRebuildTest extends TestCase
{
    use BuildsReadModelRebuildFixtures;
    use DatabaseMigrations;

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
    }

    protected function tearDown(): void
    {
        $this->clearRebuildHeartbeat();
        parent::tearDown();
    }

    /**
     * 利用者Bの連携を作り、そのトークンで打刻を1件記録する。Web打刻は利用者Aが行う。
     *
     * @return array{web_user: User, integration_user: User, integration_id: string}
     */
    private function recordWebAndIntegrationPunches(): array
    {
        $webUser = $this->createEventUser('Web Employee');
        $this->actingAsEventUser($webUser)->postJson('/api/attendance-punches', [
            'work_date' => self::WORK_DATE,
            'punch_type' => 'clock_in',
            'punched_at' => '2026-07-09T09:00:00+09:00',
        ])->assertSuccessful();

        $integrationUser = $this->createEventUser('Integration Employee');
        $created = $this->actingAsEventUser($integrationUser)->postJson('/api/users/me/integrations', [
            'client_type' => IntegrationClientType::MCP_CLIENT,
            'client_name' => '打刻連携',
            'purpose' => '打刻',
            'scopes' => [IntegrationScopeType::ATTENDANCE_SELF_CLOCK],
        ])->assertCreated();

        $this->app['auth']->forgetGuards();
        $this->flushHeaders()->withToken((string) $created->json('token'))->postJson('/api/attendance-punches', [
            'work_date' => self::WORK_DATE,
            'punch_type' => 'clock_in',
            'punched_at' => '2026-07-09T10:00:00+09:00',
        ])->assertSuccessful();

        return [
            'web_user' => $webUser,
            'integration_user' => $integrationUser,
            'integration_id' => (string) $created->json('integration.id'),
        ];
    }

    /** 指定した打刻イベントのpayloadから、キーを1つ取り除く(過去のイベントの形を再現する)。 */
    private function removeEventPropertyFromPunchRecorded(string $integrationUserId, string $key): void
    {
        $rows = DB::table('stored_events')->where('event_class', 'attendance_punch.recorded')->get();
        foreach ($rows as $row) {
            $properties = json_decode((string) $row->event_properties, true);
            if (($properties['userId'] ?? null) !== $integrationUserId) {
                continue;
            }
            unset($properties[$key]);
            DB::table('stored_events')->where('id', $row->id)->update(['event_properties' => json_encode($properties)]);
        }
    }

    /** @return array<string, string|null> 利用者のpunchのsourceとintegration_id(利用者ID → [source, integration_id]) */
    private function punchesByUser(): array
    {
        return DB::table('attendance_punches')->orderBy('punched_at')->get()
            ->mapWithKeys(fn ($row) => [$row->user_id => [$row->source, $row->integration_id]])
            ->all();
    }

    public function test_rebuilding_keeps_the_source_and_integration_id_and_the_integration_reference_is_valid(): void
    {
        $fixture = $this->recordWebAndIntegrationPunches();
        $before = $this->punchesByUser();

        (new ReadModelRebuilder)->rebuild(false);

        $this->assertSame($before, $this->punchesByUser());
        $this->assertSame(
            ['integration:mcp_client', $fixture['integration_id']],
            $this->punchesByUser()[$fixture['integration_user']->id],
        );
        // 連携行への参照が、作り直し後も存在する連携行を指している。
        $this->assertSame(0, DB::table('attendance_punches')
            ->whereNotNull('integration_id')
            ->whereNotIn('integration_id', DB::table('application_integrations')->select('id'))
            ->count());
    }

    public function test_a_past_recorded_event_without_integration_id_is_restorable_and_rebuilds_with_null(): void
    {
        $fixture = $this->recordWebAndIntegrationPunches();
        $this->removeEventPropertyFromPunchRecorded($fixture['integration_user']->id, 'integrationId');

        $this->assertSame([], (new EventRestorabilityChecker)->checkTable('stored_events'));

        (new ReadModelRebuilder)->rebuild(false);

        // 入力元(source)はイベントのpayloadに残っているため維持し、integration_idだけnullになる。
        $this->assertSame(
            ['integration:mcp_client', null],
            $this->punchesByUser()[$fixture['integration_user']->id],
        );
        $this->assertSame(['web', null], $this->punchesByUser()[$fixture['web_user']->id]);
    }

    public function test_a_past_recorded_event_without_is_offline_is_reported_by_the_restorability_check(): void
    {
        $fixture = $this->recordWebAndIntegrationPunches();
        $this->removeEventPropertyFromPunchRecorded($fixture['integration_user']->id, 'isOffline');

        // isOfflineは既定値を持たないため、欠けた過去のイベントは復元できず、種別ごとに報告される
        // (integrationIdのような既定値付きの追加とは扱いが異なる)。
        $failures = (new EventRestorabilityChecker)->checkTable('stored_events');

        $this->assertSame(['attendance_punch.recorded'], array_keys($failures));
        $this->assertSame(1, $failures['attendance_punch.recorded']['count']);
    }
}
