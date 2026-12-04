<?php

namespace Tests\Feature\EventSourcing;

use App\Domain\EventSourcing\Rebuild\ReleaseMigrator;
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
 * リリース移行(`events:migrate-release`)の経路で、特別休暇の種別の移行(段4。種別の参照の読み替え・孤児の参照の中止)の規則を確かめるテスト。
 * 単独の移行コマンドは削除済み(docs/changesets/20261204-test-speed-and-migration-cleanup 論点B)。
 * 旧い形式の入力→新しい形式の結果と、補えない・対応が付かない場合に何も変えずに止まることを確かめる。
 */
class ReleaseSpecialLeaveTypeRulesTest extends TestCase
{
    private const RELEASE_COMMAND = 'events:migrate-release';

    use CreatesSpecialLeaveTypes;

    use BuildsReadModelRebuildFixtures;
    use DatabaseMigrations;

    private const COMMAND = 'events:migrate-release';

    private const GRANT_COMMAND = 'events:migrate-release';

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
            fn (string $name) => str_starts_with($name, ReleaseMigrator::BACKUP_PREFIX),
        ));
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

        $this->artisan(self::RELEASE_COMMAND, ['--execute' => true])->assertExitCode(1);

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

        $this->artisan(self::RELEASE_COMMAND, ['--execute' => true])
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

        $this->artisan(self::RELEASE_COMMAND, ['--execute' => true])
            ->assertExitCode(1);

        $this->assertSame($events, $this->storedEvents(), '書き換えは全て戻る');
        $this->assertSame($types, $this->typesSnapshot());
        $this->assertCount(1, $this->backupTables(), 'バックアップ表は残る');
        $this->assertSame(0, DB::transactionLevel());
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
