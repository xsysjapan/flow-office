<?php

namespace Tests\Feature\Leave;

use App\Domain\SpecialLeaveAccount\Support\SpecialLeaveAllocationPlanner;
use App\Models\Role;
use App\Models\SpecialLeaveGrant;
use App\Models\SpecialLeaveGrantStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\CreatesSpecialLeaveTypes;
use Tests\TestCase;

/**
 * 特別休暇の残数の期限判定(本人の残数・grants/mine・GET /leave/balance/mine)と、充当判定
 * (SpecialLeaveAllocationPlanner: 利用日時点で失効していない付与へ充当)が同じ境界(失効日当日は有効)で
 * 一致することを固定する。ずれると、残数に出ている日数を申請で消化できない(または逆)不整合になる。
 */
class SpecialLeaveExpiryMatchesAllocationTest extends TestCase
{
    use CreatesSpecialLeaveTypes;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-21 12:00:00', 'Asia/Tokyo'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_the_balance_and_the_planner_agree_on_which_grants_are_usable_on_the_day(): void
    {
        $hr = User::factory()->create();
        $this->assignRole($hr, Role::query()->create(['code' => Role::HR_STAFF, 'name' => '人事担当者']));
        $employee = User::factory()->create();
        $type = $this->createSpecialLeaveType(['name' => '慶弔休暇']);

        $grant = fn (?string $expiresOn, float $days, string $grantedOn) => $this->actingAs($hr)->postJson('/api/special-leave/grants', [
            'user_id' => $employee->id,
            'special_leave_type_id' => $type->id,
            'granted_on' => $grantedOn,
            'expires_on' => $expiresOn,
            'granted_days' => $days,
            'grant_reason' => '付与',
        ])->assertCreated()->json('id');

        $expiresToday = $grant('2026-12-21', 4, '2026-07-01');
        $expiresYesterday = $grant('2026-12-20', 3, '2026-07-02');
        $noExpiry = $grant(null, 2, '2026-07-03');
        $expiresTomorrow = $grant('2026-12-22', 1, '2026-07-04');

        $balance = $this->actingAs($employee)->getJson('/api/leave/balance/mine')->assertOk()->json('data.special.0');
        $mine = $this->actingAs($employee)->getJson('/api/special-leave/grants/mine')->assertOk()->json();

        // 残数: 当日・無期限・翌日は算入、前日は算入しない。
        $this->assertEquals(7.0, $balance['total_remaining_days']);
        $this->assertEqualsCanonicalizing([$expiresToday, $noExpiry, $expiresTomorrow], array_column($mine, 'id'));

        // 充当判定: 同じ付与(残数・失効日)を同じ利用日で渡すと、残数と同じ日数が充当できる。前日失効の付与は充当されない。
        $planner = app(SpecialLeaveAllocationPlanner::class);
        $inputs = SpecialLeaveGrant::query()->where('user_id', $employee->id)->get()->map(fn (SpecialLeaveGrant $g) => [
            'grantId' => $g->id,
            'expiresOn' => $g->expires_on?->toDateString(),
            'grantedDays' => (float) $g->granted_days,
            'allocatedTotal' => (float) $g->used_days,
            'revoked' => $g->status !== SpecialLeaveGrantStatus::ACTIVE,
        ])->all();

        $plan = $planner->plan('2026-12-21', 100.0, $inputs);
        $allocated = array_sum(array_column($plan, 'allocatedDays'));

        $this->assertEqualsWithDelta($balance['total_remaining_days'], $allocated, 0.0001);
        $this->assertEqualsCanonicalizing([$expiresToday, $noExpiry, $expiresTomorrow], array_column($plan, 'grantId'));
        $this->assertNotContains($expiresYesterday, array_column($plan, 'grantId'));
    }
}
