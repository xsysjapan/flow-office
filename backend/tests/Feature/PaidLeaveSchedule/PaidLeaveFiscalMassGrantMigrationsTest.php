<?php

namespace Tests\Feature\PaidLeaveSchedule;

use App\Models\PaidLeaveGrantRule;
use App\Models\PaidLeaveGrantRuleStep;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesPaidLeaveGrants;
use Tests\TestCase;

/**
 * 初期の全社の有給付与ルールを直接書いていた過去のマイグレーションの確認(変更セット 20261128-grant-rules-events 論点3)。
 *
 * - 新しいDBでは、過去のマイグレーションはデータを書かない(全社のルールはシーダー・オンボーディングがCommandで作る)。
 * - 既存のDB(全社のルールが既にある)では、従来どおり段の写しと名前の変更が行われる。
 */
class PaidLeaveFiscalMassGrantMigrationsTest extends TestCase
{
    use CreatesPaidLeaveGrants;
    use RefreshDatabase;

    private const SEED_MIGRATION = '2026_09_14_000001_seed_global_mass_grant_paid_leave_rule.php';

    private const STATUTORY_MIGRATION = '2026_10_21_000004_seed_statutory_steps_and_migrate_proportional_paid_leave_grant_rule_steps.php';

    private function runMigration(string $file): void
    {
        $migration = require database_path('migrations/'.$file);
        $migration->up();
    }

    public function test_the_global_rule_migration_writes_no_rule_on_a_new_database(): void
    {
        $this->assertSame(0, PaidLeaveGrantRule::query()->count());

        $this->runMigration(self::SEED_MIGRATION);

        $this->assertSame(0, PaidLeaveGrantRule::query()->count());
    }

    public function test_the_statutory_migration_writes_no_steps_on_a_new_database(): void
    {
        $this->publishPaidLeaveGrantPolicy([['continuous_service_months' => 6, 'grant_days' => 10]]);

        $this->runMigration(self::STATUTORY_MIGRATION);

        $this->assertSame(0, PaidLeaveGrantRuleStep::query()->count());
        $this->assertSame(0, PaidLeaveGrantRule::query()->count());
    }

    public function test_on_an_existing_database_an_empty_global_rule_gets_the_statutory_steps_and_the_new_name(): void
    {
        $this->publishPaidLeaveGrantPolicy([
            ['continuous_service_months' => 6, 'grant_days' => 10],
            ['continuous_service_months' => 18, 'grant_days' => 11],
        ]);
        $this->publishPaidLeaveProportionalGrantPolicy([
            ['weekly_scheduled_days_category' => '4', 'continuous_service_months' => 6, 'grant_days' => 7],
            ['weekly_scheduled_days_category' => '1', 'continuous_service_months' => 6, 'grant_days' => 1],
        ]);
        // 既存のDB: 旧の名前の全社のルールが、段の無いまま残っている。
        $ruleId = $this->createPaidLeaveGrantRule(['name' => '全社共通(4月一斉付与)']);

        $this->runMigration(self::STATUTORY_MIGRATION);

        $this->assertSame('全社共通(年度はじめ一斉付与)', PaidLeaveGrantRule::query()->findOrFail($ruleId)->name);

        $steps = PaidLeaveGrantRuleStep::query()->where('rule_id', $ruleId)
            ->get(['grant_category', 'continuous_service_months', 'grant_days'])
            ->map(fn ($step) => [$step->grant_category, (int) $step->continuous_service_months, (int) $step->grant_days])
            ->all();

        $this->assertEqualsCanonicalizing([
            ['normal', 6, 10],
            ['normal', 18, 11],
            ['proportional_4', 6, 7],
            ['proportional_1', 6, 1],
        ], $steps);
    }

    public function test_on_an_existing_database_a_global_rule_that_already_has_steps_is_not_changed(): void
    {
        $this->publishPaidLeaveGrantPolicy([['continuous_service_months' => 6, 'grant_days' => 10]]);
        $ruleId = $this->createPaidLeaveGrantRule(['name' => '全社共通(4月一斉付与)'], [
            ['continuous_service_months' => 6, 'grant_days' => 12],
        ]);

        $this->runMigration(self::STATUTORY_MIGRATION);

        $this->assertSame(['6:12'], PaidLeaveGrantRuleStep::query()->where('rule_id', $ruleId)
            ->get(['continuous_service_months', 'grant_days'])
            ->map(fn ($step) => $step->continuous_service_months.':'.(int) $step->grant_days)
            ->all());
    }
}
