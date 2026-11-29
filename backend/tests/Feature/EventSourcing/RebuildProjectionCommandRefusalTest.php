<?php

namespace Tests\Feature\EventSourcing;

use App\Domain\EventSourcing\Rebuild\LegacyGrantRuleDetector;
use App\Models\PaidLeaveGrantRule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * `projections:rebuild`・`attendance:rebuild-calculation-projections` の拒否検査(低。docs/27「作り直しは拒否」と挙動を一致させる)。
 *
 * - projections:rebuild は全Projectorを再生するので、作り直し(`ReadModelRebuilder::rebuild`)と同じく、保留中の検出器が1つでもあれば拒否する。
 * - attendance:rebuild-calculation-projections は勤怠計算の3つのProjectorだけを再生する。それらは付与ルール等の表もイベントも読まないので、
 *   付与ルールの保留では拒否しない。ただし勤務形態のイベント(真偽値の改名の対象)を読むので、旧項目名の真偽値では拒否する。
 */
class RebuildProjectionCommandRefusalTest extends TestCase
{
    use RefreshDatabase;

    /** 親のイベントが無い旧形式の有給の付与ルール(整数のID)。 */
    private function insertLegacyGrantRule(): void
    {
        DB::table('paid_leave_grant_rules')->insert([
            'id' => '900', 'name' => '旧形式の行', 'work_style_id' => null, 'min_attendance_rate' => 80,
            'first_grant_after_months' => 6, 'grant_cycle_months' => 12, 'grant_cycle_type' => PaidLeaveGrantRule::CYCLE_TYPE_MASS_GRANT_MONTH,
            'is_active' => true, 'created_at' => '2026-04-01 09:00:00', 'updated_at' => '2026-04-01 09:00:00',
        ]);
    }

    /** 旧項目名(system_generated)の勤務形態のイベント(真偽値の改名の対象)。 */
    private function insertLegacyBooleanWorkStyleEvent(): void
    {
        DB::table('stored_events')->insert([
            'aggregate_uuid' => (string) Str::uuid(), 'aggregate_version' => 1, 'event_version' => 1,
            'event_class' => 'work_style.created',
            'event_properties' => json_encode(['attributes' => ['system_generated' => true]], JSON_THROW_ON_ERROR),
            'meta_data' => json_encode([], JSON_THROW_ON_ERROR), 'created_at' => '2026-04-01 09:00:00',
        ]);
    }

    public function test_projections_rebuild_runs_when_nothing_is_pending(): void
    {
        $this->artisan('projections:rebuild')->assertExitCode(0);
    }

    public function test_projections_rebuild_refuses_while_a_legacy_grant_rule_is_pending_and_changes_nothing(): void
    {
        $this->insertLegacyGrantRule();
        $before = DB::table('paid_leave_grant_rules')->get()->map(fn ($r) => (array) $r)->all();

        $this->artisan('projections:rebuild')
            ->expectsOutputToContain(LegacyGrantRuleDetector::COMMAND)
            ->assertExitCode(1);

        $this->assertSame($before, DB::table('paid_leave_grant_rules')->get()->map(fn ($r) => (array) $r)->all());
    }

    public function test_projections_rebuild_refuses_for_a_single_projector_too_while_a_legacy_grant_rule_is_pending(): void
    {
        $this->insertLegacyGrantRule();

        $this->artisan('projections:rebuild', ['projector' => 'AttendanceDailyCalculationProjector'])
            ->expectsOutputToContain(LegacyGrantRuleDetector::COMMAND)
            ->assertExitCode(1);
    }

    public function test_attendance_calculation_rebuild_runs_while_only_the_grant_rule_is_pending_and_leaves_that_table_alone(): void
    {
        // 勤怠計算の3つのProjectorは付与ルールの表もイベントも読まないため、この保留では拒否しない。
        $this->insertLegacyGrantRule();
        $before = DB::table('paid_leave_grant_rules')->get()->map(fn ($r) => (array) $r)->all();

        $this->artisan('attendance:rebuild-calculation-projections')->assertExitCode(0);

        $this->assertSame($before, DB::table('paid_leave_grant_rules')->get()->map(fn ($r) => (array) $r)->all());
    }

    public function test_attendance_calculation_rebuild_refuses_while_a_legacy_boolean_property_is_pending(): void
    {
        // 勤務形態のイベントは真偽値の改名の対象なので、旧項目名が残る間は拒否する(projections:rebuild と同じ)。
        $this->insertLegacyBooleanWorkStyleEvent();

        $this->artisan('attendance:rebuild-calculation-projections')
            ->expectsOutputToContain('events:rename-boolean-properties')
            ->assertExitCode(1);
    }
}
