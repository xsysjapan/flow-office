<?php

namespace Tests\Unit\PaidLeaveSchedule;

use App\Models\PaidLeaveGrantPolicy;
use App\Models\PaidLeaveProportionalGrantPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesPaidLeaveGrants;
use Tests\TestCase;

/**
 * 法定付与表の参照(通常・比例。継続勤務月数が最大一致するステップ、版ごとの参照)。
 * 表はCommand(版の公開)で作る。無効な版は公開のCommandでは作れないため対象外。
 */
class PaidLeaveGrantPolicyTest extends TestCase
{
    use CreatesPaidLeaveGrants;
    use RefreshDatabase;

    public function test_it_returns_the_grant_days_of_the_exact_months(): void
    {
        $version = $this->publishPaidLeaveGrantPolicy([
            ['continuous_service_months' => 6, 'grant_days' => 10],
            ['continuous_service_months' => 18, 'grant_days' => 11],
        ]);

        $this->assertSame(10.0, PaidLeaveGrantPolicy::grantDaysFor(6, $version));
        $this->assertSame(11.0, PaidLeaveGrantPolicy::grantDaysFor(18, $version));
    }

    public function test_it_uses_the_largest_step_not_above_the_months(): void
    {
        $version = $this->publishPaidLeaveGrantPolicy([
            ['continuous_service_months' => 6, 'grant_days' => 10],
            ['continuous_service_months' => 18, 'grant_days' => 11],
        ]);

        $this->assertSame(10.0, PaidLeaveGrantPolicy::grantDaysFor(12, $version));
        $this->assertSame(11.0, PaidLeaveGrantPolicy::grantDaysFor(200, $version));
    }

    public function test_it_returns_null_when_no_step_is_at_or_below_the_months(): void
    {
        $version = $this->publishPaidLeaveGrantPolicy([
            ['continuous_service_months' => 6, 'grant_days' => 10],
        ]);

        $this->assertNull(PaidLeaveGrantPolicy::grantDaysFor(3, $version));
    }

    public function test_each_version_is_looked_up_separately(): void
    {
        $v1 = $this->publishPaidLeaveGrantPolicy([['continuous_service_months' => 6, 'grant_days' => 10]]);
        $v2 = $this->publishPaidLeaveGrantPolicy([['continuous_service_months' => 6, 'grant_days' => 12]]);

        $this->assertSame(10.0, PaidLeaveGrantPolicy::grantDaysFor(6, $v1));
        $this->assertSame(12.0, PaidLeaveGrantPolicy::grantDaysFor(6, $v2));
        $this->assertSame($v2, PaidLeaveGrantPolicy::latestVersion());
    }

    public function test_the_proportional_table_is_looked_up_by_category(): void
    {
        $version = $this->publishPaidLeaveProportionalGrantPolicy([
            ['weekly_scheduled_days_category' => '4', 'continuous_service_months' => 6, 'grant_days' => 7],
            ['weekly_scheduled_days_category' => '3', 'continuous_service_months' => 6, 'grant_days' => 5],
            ['weekly_scheduled_days_category' => '2', 'continuous_service_months' => 12, 'grant_days' => 3],
            ['weekly_scheduled_days_category' => '2', 'continuous_service_months' => 18, 'grant_days' => 4],
        ]);

        $this->assertSame(7.0, PaidLeaveProportionalGrantPolicy::grantDaysFor('4', 6, $version));
        $this->assertSame(5.0, PaidLeaveProportionalGrantPolicy::grantDaysFor('3', 6, $version));
        $this->assertSame(3.0, PaidLeaveProportionalGrantPolicy::grantDaysFor('2', 12, $version));
        $this->assertSame(4.0, PaidLeaveProportionalGrantPolicy::grantDaysFor('2', 18, $version));
        $this->assertNull(PaidLeaveProportionalGrantPolicy::grantDaysFor('1', 6, $version));
    }
}
