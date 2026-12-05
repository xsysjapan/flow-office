<?php

namespace Tests\Feature\PaidLeaveSchedule;

use App\Domain\EventSourcing\Rebuild\ReadModelRebuilder;
use App\Domain\EventSourcing\Rebuild\ReadModelTableLister;
use App\Jobs\ReapplyPaidLeaveSchedulePolicyJob;
use App\Models\PaidLeaveGrantPolicy;
use App\Models\PaidLeaveGrantRule;
use App\Models\PaidLeaveGrantRuleStep;
use App\Models\PaidLeaveProportionalGrantPolicy;
use App\Models\WorkStyle;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\EventSourcing\Concerns\BuildsReadModelRebuildFixtures;
use Tests\Support\CreatesPaidLeaveGrants;
use Tests\TestCase;

/**
 * 有給の付与ルール・法定の付与表(Projectorが書く表)は、ReadModelを空にして再生(作り直し)しても同じ内容になること
 * (変更セット 20261128-grant-rules-events 論点2・3)。作り直しは付与ルールの表を消さず、Jobも積まない。
 */
class PaidLeaveGrantRuleRebuildTest extends TestCase
{
    use BuildsReadModelRebuildFixtures;
    use CreatesPaidLeaveGrants;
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

    /**
     * @return array<string, mixed>
     */
    private function snapshot(): array
    {
        $rules = PaidLeaveGrantRule::query()->orderBy('name')->get()
            ->map(fn (PaidLeaveGrantRule $rule) => $rule->only(['id', 'name', 'work_style_id', 'min_attendance_rate', 'first_grant_after_months', 'grant_cycle_months', 'grant_cycle_type', 'is_active']))
            ->all();

        // 段の主キーは連番(作り直しで変わりうる)ので、比較は親ごとの内容で行う。
        $steps = PaidLeaveGrantRuleStep::query()
            ->orderBy('rule_id')->orderBy('grant_category')->orderBy('continuous_service_months')
            ->get(['rule_id', 'grant_category', 'continuous_service_months', 'grant_days'])
            ->map(fn ($step) => $step->toArray())
            ->all();

        $normal = PaidLeaveGrantPolicy::query()->orderBy('version')->orderBy('continuous_service_months')
            ->get(['version', 'continuous_service_months', 'grant_days', 'effective_from', 'is_active'])
            ->map(fn ($row) => $row->toArray())
            ->all();

        $proportional = PaidLeaveProportionalGrantPolicy::query()->orderBy('version')->orderBy('weekly_scheduled_days_category')->orderBy('continuous_service_months')
            ->get(['version', 'weekly_scheduled_days_category', 'continuous_service_months', 'grant_days', 'effective_from', 'is_active'])
            ->map(fn ($row) => $row->toArray())
            ->all();

        return compact('rules', 'steps', 'normal', 'proportional');
    }

    public function test_the_rules_steps_and_policies_are_the_same_after_a_rebuild(): void
    {
        $workStyle = WorkStyle::query()->create([
            'code' => 'PROP', 'name' => '週3日', 'work_time_system' => WorkStyle::WORK_TIME_SYSTEM_FIXED,
            'workday_boundary_type' => WorkStyle::WORKDAY_BOUNDARY_MIDNIGHT, 'prescribed_daily_minutes' => 480,
            'prescribed_weekly_minutes' => 1440, 'weekly_scheduled_days' => 3, 'legal_holiday_rule' => WorkStyle::LEGAL_HOLIDAY_RULE_WEEKLY,
        ]);

        $this->publishPaidLeaveGrantPolicy([['continuous_service_months' => 6, 'grant_days' => 10]]);
        $this->publishPaidLeaveGrantPolicy([['continuous_service_months' => 6, 'grant_days' => 10]]);
        $this->publishPaidLeaveProportionalGrantPolicy([['weekly_scheduled_days_category' => '3', 'continuous_service_months' => 6, 'grant_days' => 5]]);

        $ruleId = $this->createPaidLeaveGrantRule(['name' => '全社', 'grant_cycle_type' => PaidLeaveGrantRule::CYCLE_TYPE_MASS_GRANT_MONTH], [
            ['continuous_service_months' => 6, 'grant_days' => 10],
            ['grant_category' => 'proportional_3', 'continuous_service_months' => 6, 'grant_days' => 5],
        ]);
        $this->createPaidLeaveGrantRule(['name' => '勤務形態', 'work_style_id' => $workStyle->id, 'grant_cycle_type' => PaidLeaveGrantRule::CYCLE_TYPE_ANNIVERSARY], [
            ['continuous_service_months' => 18, 'grant_days' => 11],
        ]);
        $this->updatePaidLeaveGrantRule($ruleId, ['min_attendance_rate' => 75], [
            ['continuous_service_months' => 6, 'grant_days' => 11],
        ]);
        $inactive = $this->createPaidLeaveGrantRule(['name' => '無効', 'is_active' => false]);
        $this->deletePaidLeaveGrantRule($inactive);

        $before = $this->snapshot();
        $this->assertCount(2, $before['rules']);
        $this->assertCount(2, $before['steps']);
        $this->assertCount(2, $before['normal']);
        $this->assertCount(1, $before['proportional']);

        (new ReadModelRebuilder)->rebuild(false);

        $this->assertSame($before, $this->snapshot());
    }

    public function test_the_grant_rule_and_policy_tables_are_rebuild_targets(): void
    {
        $tables = (new ReadModelTableLister)->tables(app_path('Domain'));

        foreach (['paid_leave_grant_rules', 'paid_leave_grant_rule_steps', 'paid_leave_grant_policies', 'paid_leave_proportional_grant_policies'] as $table) {
            $this->assertArrayHasKey($table, $tables);
        }
    }

    public function test_a_rebuild_does_not_queue_the_reapply_job(): void
    {
        $this->createPaidLeaveGrantRule(['name' => '全社']);
        $this->publishPaidLeaveGrantPolicy([['continuous_service_months' => 6, 'grant_days' => 10]]);
        Queue::fake();

        (new ReadModelRebuilder)->rebuild(false);

        Queue::assertNotPushed(ReapplyPaidLeaveSchedulePolicyJob::class);
        $this->assertSame(1, PaidLeaveGrantRule::query()->count());
    }

    public function test_the_rule_id_column_is_a_string_key(): void
    {
        $this->assertNotContains(Schema::getColumnType('paid_leave_grant_rules', 'id'), ['integer', 'bigint']);
        $this->assertNotContains(Schema::getColumnType('paid_leave_grant_rule_steps', 'rule_id'), ['integer', 'bigint']);
    }
}
