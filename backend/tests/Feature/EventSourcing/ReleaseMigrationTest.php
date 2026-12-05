<?php

namespace Tests\Feature\EventSourcing;

use App\Domain\EventSourcing\Rebuild\GrantRuleBackfillPlanner;
use App\Domain\EventSourcing\Rebuild\LegacyGrantRuleDetector;
use App\Domain\EventSourcing\Rebuild\LegacySpecialLeaveTypeDetector;
use App\Domain\EventSourcing\Rebuild\RebuildBlockers;
use App\Domain\EventSourcing\Rebuild\ReleaseMigrator;
use App\Domain\EventSourcing\Rebuild\SpecialLeaveTypeIds;
use App\Models\PaidLeaveGrantRule;
use App\Models\PaidLeaveGrantRuleStep;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\EventSourcing\Concerns\BuildsReadModelRebuildFixtures;
use Tests\Support\CreatesSpecialLeaveTypes;
use Tests\TestCase;

/**
 * リリース移行(`events:migrate-release`)の統括役のテスト(docs/changesets/20261129-migration-review-fixes 論点高1・テスト)。
 *
 * 旧形式の付与ルール・特別休暇の種別(番号の振り直し1回・作り直し1回・検証)を、試し実行・本実行・2回目・失敗時の全戻し・
 * バックアップ表の名前の衝突で確かめる。真偽値・利用者・一括操作・Drafted の段は、各移行のテストで確かめている(このテストは
 * 付与ルール・特別休暇の段を通す)。
 */
class ReleaseMigrationTest extends TestCase
{
    use BuildsReadModelRebuildFixtures;
    use CreatesSpecialLeaveTypes;
    use DatabaseMigrations;

    private const COMMAND = 'events:migrate-release';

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
     * 旧形式の付与ルール(有給・特別休暇)と特別休暇の種別を入れる(旧形式の行はイベントを作らない)。イベントは利用者の作成だけ(番号の振り直しを確かめるため)。
     *
     * @return string 旧い種別のID
     */
    private function makeLegacyRows(): string
    {
        $this->createEventAdmin();
        $typeId = (string) $this->insertLegacySpecialLeaveTypeRow(['name' => '慶弔休暇']);

        DB::table('paid_leave_grant_rules')->insert([
            ['id' => '1', 'name' => '全社・年度はじめ', 'work_style_id' => null, 'min_attendance_rate' => 80, 'first_grant_after_months' => 6, 'grant_cycle_months' => 12, 'grant_cycle_type' => PaidLeaveGrantRule::CYCLE_TYPE_MASS_GRANT_MONTH, 'is_active' => true, 'created_at' => '2026-04-01 09:00:00', 'updated_at' => '2026-05-01 09:00:00'],
        ]);
        DB::table('paid_leave_grant_rule_steps')->insert([
            ['rule_id' => '1', 'grant_category' => PaidLeaveGrantRuleStep::CATEGORY_NORMAL, 'continuous_service_months' => 6, 'grant_days' => 10, 'created_at' => '2026-04-01 09:00:00', 'updated_at' => '2026-04-01 09:00:00'],
        ]);
        DB::table('paid_leave_grant_policies')->insert([
            ['version' => 'v1', 'continuous_service_months' => 6, 'grant_days' => 10.0, 'effective_from' => '2026-04-01', 'is_active' => true, 'created_at' => '2026-04-01 08:00:00', 'updated_at' => '2026-04-01 08:00:00'],
        ]);
        DB::table('special_leave_grant_rules')->insert([
            'id' => '1', 'special_leave_type_id' => $typeId, 'name' => '慶弔の付与', 'work_style_id' => null, 'min_attendance_rate' => 80,
            'first_grant_after_months' => 0, 'grant_cycle_months' => 12, 'expires_after_months' => null, 'is_active' => true,
            'created_at' => '2026-05-01 09:00:00', 'updated_at' => '2026-05-01 09:00:00',
        ]);
        DB::table('special_leave_grant_rule_steps')->insert([
            ['rule_id' => '1', 'continuous_service_months' => 0, 'grant_days' => 1, 'created_at' => '2026-05-01 09:00:00', 'updated_at' => '2026-05-01 09:00:00'],
        ]);

        return $typeId;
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

    private function pendingNames(): array
    {
        return array_keys(RebuildBlockers::pending());
    }

    public function test_a_dry_run_changes_nothing_and_keeps_no_backup(): void
    {
        $this->makeLegacyRows();
        $before = $this->storedEvents();
        $rules = DB::table('special_leave_grant_rules')->get()->map(fn ($row) => (array) $row)->all();

        $this->artisan(self::COMMAND)->expectsOutputToContain('試し実行')->assertExitCode(0);

        $this->assertSame($before, $this->storedEvents());
        $this->assertSame($rules, DB::table('special_leave_grant_rules')->get()->map(fn ($row) => (array) $row)->all());
        $this->assertSame([], $this->backupTables());
        $this->assertContains(LegacyGrantRuleDetector::class, $this->pendingNames());
        $this->assertContains(LegacySpecialLeaveTypeDetector::class, $this->pendingNames());
    }

    public function test_the_execute_clears_the_legacy_grant_rules_and_types_in_one_pass_and_the_second_run_has_nothing_to_do(): void
    {
        $legacyTypeId = $this->makeLegacyRows();

        $this->artisan(self::COMMAND, ['--execute' => true])->expectsOutputToContain('検証に合格')->assertExitCode(0);

        $this->assertSame([], RebuildBlockers::pending(), '保留が無くなる');
        $this->assertCount(1, $this->backupTables(), 'バックアップ表は1組(stored_events・補正ログ)');
        $this->assertSame(1, DB::table('stored_events')->where('event_class', 'special_leave_type.created')->count());
        $this->assertSame(SpecialLeaveTypeIds::uuid5($legacyTypeId), DB::table('special_leave_grant_rules')->value('special_leave_type_id'));

        $this->artisan(self::COMMAND, ['--execute' => true])->expectsOutputToContain('対象なし')->assertExitCode(0);
        $this->assertCount(1, $this->backupTables(), '2回目はバックアップを作らない');
        $this->artisan('read-models:rebuild', ['--dry-run' => true])->assertExitCode(0);
    }

    public function test_a_failure_inside_the_transaction_rolls_everything_back_and_keeps_the_backup(): void
    {
        $this->makeLegacyRows();
        $before = $this->storedEvents();
        $rules = DB::table('special_leave_grant_rules')->get()->map(fn ($row) => (array) $row)->all();

        // 時間の上限を0にすると、番号の振り直し(トランザクションの中)の後の検査で止まる。
        config(['read_model_rebuild.time_limit_minutes' => 0]);
        $this->artisan(self::COMMAND, ['--execute' => true])->assertExitCode(1);

        $this->assertSame($before, $this->storedEvents(), 'stored_events は元どおり');
        $this->assertSame($rules, DB::table('special_leave_grant_rules')->get()->map(fn ($row) => (array) $row)->all());
        $this->assertNotEmpty($this->pendingNames(), '保留は残ったまま');
        $this->assertCount(1, $this->backupTables(), '失敗しても、バックアップ表は残る');
    }

    public function test_nothing_to_do_on_a_clean_database_and_no_backup_is_made(): void
    {
        $this->artisan(self::COMMAND, ['--execute' => true])->expectsOutputToContain('対象なし')->assertExitCode(0);

        $this->assertSame([], $this->backupTables());
    }

    public function test_the_legacy_grant_rule_gets_the_id_the_planner_maps_it_to(): void
    {
        $this->makeLegacyRows();

        $this->artisan(self::COMMAND, ['--execute' => true])->assertExitCode(0);

        $this->assertContains(GrantRuleBackfillPlanner::paidRuleId('1'), DB::table('paid_leave_grant_rules')->pluck('id')->all());
    }
}
