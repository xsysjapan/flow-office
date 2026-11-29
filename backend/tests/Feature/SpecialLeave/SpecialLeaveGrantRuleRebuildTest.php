<?php

namespace Tests\Feature\SpecialLeave;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\EventSourcing\Rebuild\ReadModelRebuilder;
use App\Domain\EventSourcing\Rebuild\ReadModelTableLister;
use App\Domain\SpecialLeave\Commands\CreateSpecialLeaveGrantRule;
use App\Models\SpecialLeaveGrantRule;
use App\Models\SpecialLeaveGrantRuleStep;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\Feature\EventSourcing\Concerns\BuildsReadModelRebuildFixtures;
use Tests\TestCase;
use Tests\Support\CreatesSpecialLeaveTypes;

/**
 * 特別休暇の付与ルールの表(special_leave_grant_rules・special_leave_grant_rule_steps)は、ReadModelを空にして
 * 再生(作り直し)しても同じ内容になること。実際に全テーブルを空にして再生するので DatabaseMigrations を使う。
 */
class SpecialLeaveGrantRuleRebuildTest extends TestCase
{
    use CreatesSpecialLeaveTypes;

    use BuildsReadModelRebuildFixtures;
    use DatabaseMigrations;

    public function runDatabaseMigrations()
    {
        $this->runRebuildDatabaseMigrations();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->clearRebuildHeartbeat();
        $this->seedAccessControl();
    }

    protected function tearDown(): void
    {
        $this->clearRebuildHeartbeat();
        parent::tearDown();
    }

    /** @return array{rules: array<string, array<string, mixed>>, steps: list<array<string, mixed>>} */
    private function snapshot(): array
    {
        $rules = [];
        foreach (SpecialLeaveGrantRule::query()->orderBy('id')->get() as $rule) {
            $rules[(string) $rule->id] = $rule->only([
                'special_leave_type_id', 'name', 'work_style_id', 'min_attendance_rate', 'first_grant_after_months',
                'grant_cycle_months', 'expires_after_months', 'is_active',
            ]);
        }

        // 段の主キーは連番(作り直しで変わりうる)ので、比較は親ごとの内容で行う。
        $steps = SpecialLeaveGrantRuleStep::query()
            ->orderBy('rule_id')->orderBy('continuous_service_months')
            ->get(['rule_id', 'continuous_service_months', 'grant_days'])
            ->map(fn ($step) => $step->only(['rule_id', 'continuous_service_months', 'grant_days']))
            ->all();

        return ['rules' => $rules, 'steps' => $steps];
    }

    public function test_the_rules_and_steps_are_the_same_after_a_rebuild(): void
    {
        $type = $this->createSpecialLeaveType(['name' => '慶弔休暇', 'is_active' => true, 'requires_grant' => true]);
        $bus = app(CommandBus::class);

        $bus->dispatch(new CreateSpecialLeaveGrantRule(
            specialLeaveTypeId: $type->id,
            name: '誕生日休暇',
            workStyleId: null,
            minAttendanceRate: 75,
            firstGrantAfterMonths: 0,
            grantCycleMonths: 12,
            expiresAfterMonths: 6,
            isActive: true,
            steps: [
                ['continuous_service_months' => 0, 'grant_days' => 1],
                ['continuous_service_months' => 6, 'grant_days' => 2],
            ],
            actorUserId: null,
        ));
        $bus->dispatch(new CreateSpecialLeaveGrantRule($type->id, '無効のルール', null, null, null, null, null, false, [], null));

        $before = $this->snapshot();
        $this->assertCount(2, $before['rules']);
        $this->assertCount(2, $before['steps']);

        (new ReadModelRebuilder)->rebuild(false);

        $this->assertSame($before, $this->snapshot());
    }

    public function test_created_at_is_the_event_time_and_stays_the_same_after_repeated_rebuilds(): void
    {
        $type = $this->createSpecialLeaveType(['name' => '慶弔休暇', 'is_active' => true, 'requires_grant' => true]);
        $ruleId = app(CommandBus::class)->dispatch(new CreateSpecialLeaveGrantRule($type->id, '時刻の確認', null, null, null, null, null, true, [['continuous_service_months' => 0, 'grant_days' => 1]], null))->id;

        // 発生時刻を過去の固定の時刻にする(再生の時刻の現在と区別するため)。
        $at = '2026-05-01 09:00:00';
        DB::table('stored_events')->where('aggregate_uuid', $ruleId)->update(['created_at' => $at]);
        $events = DB::table('stored_events')->where('aggregate_uuid', $ruleId)->get();
        foreach ($events as $event) {
            $meta = json_decode((string) $event->meta_data, true);
            $meta['created-at'] = $at;
            DB::table('stored_events')->where('id', $event->id)->update(['meta_data' => json_encode($meta)]);
        }

        (new ReadModelRebuilder)->rebuild(false);
        $this->assertSame($at, (string) SpecialLeaveGrantRule::query()->findOrFail($ruleId)->created_at);
        (new ReadModelRebuilder)->rebuild(false);
        $this->assertSame($at, (string) SpecialLeaveGrantRule::query()->findOrFail($ruleId)->created_at);
        $this->assertSame($at, (string) SpecialLeaveGrantRuleStep::query()->where('rule_id', $ruleId)->value('created_at'));
    }

    public function test_both_tables_are_listed_as_rebuild_targets(): void
    {
        $tables = (new ReadModelTableLister)->tables(app_path('Domain'));

        $this->assertArrayHasKey('special_leave_grant_rules', $tables);
        $this->assertArrayHasKey('special_leave_grant_rule_steps', $tables);
    }
}
