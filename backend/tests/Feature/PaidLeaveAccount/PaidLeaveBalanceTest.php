<?php

namespace Tests\Feature\PaidLeaveAccount;

use App\Models\PaidLeaveGrant;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * 本人の有給残日数の合計(GET /leave/balance/mine の paid)と、既存の付与一覧(GET /paid-leave/grants/mine)の配列応答の回帰。
 * 旧 GET /paid-leave/balance/mine は GET /leave/balance/mine に置き換えて削除した(404になることも確かめる)。
 */
class PaidLeaveBalanceTest extends TestCase
{
    use RefreshDatabase;

    private function hr(): User
    {
        $hr = User::factory()->create();
        $this->assignRole($hr, Role::query()->create(['code' => Role::HR_STAFF, 'name' => '人事担当者']));

        return $hr;
    }

    private function grantOn(User $hr, User $employee, string $grantedOn, string $expiresOn, float $days = 10): string
    {
        return $this->actingAs($hr)->postJson('/api/paid-leave/grants', [
            'user_id' => $employee->id,
            'granted_on' => $grantedOn,
            'expires_on' => $expiresOn,
            'granted_days' => $days,
            'grant_reason' => '付与',
        ])->assertCreated()->json('id');
    }

    public function test_total_is_the_sum_of_remaining_days_of_the_active_grants(): void
    {
        $hr = $this->hr();
        $employee = User::factory()->create();
        $this->grantOn($hr, $employee, '2026-07-01', '2028-06-30', 10);
        $this->grantOn($hr, $employee, '2026-10-01', '2028-09-30', 0.5);
        $this->grantOn($hr, $employee, '2027-01-01', '2029-12-31', 1.5);

        $balance = $this->actingAs($employee)->getJson('/api/leave/balance/mine')->assertOk();

        $this->assertEquals(12.0, $balance->json('data.paid.total_remaining_days'));
        $this->assertCount(3, $balance->json('data.paid.grants'));
        // 期限の昇順(grants/mine と同じ)。
        $this->assertSame(['2028-06-30', '2028-09-30', '2029-12-31'], array_column($balance->json('data.paid.grants'), 'expires_on'));
    }

    public function test_total_is_zero_and_grants_are_empty_when_there_is_no_grant(): void
    {
        $employee = User::factory()->create();

        $balance = $this->actingAs($employee)->getJson('/api/leave/balance/mine')->assertOk();

        $this->assertEquals(0.0, $balance->json('data.paid.total_remaining_days'));
        $this->assertSame([], $balance->json('data.paid.grants'));
    }

    public function test_revoked_and_used_up_grants_are_excluded_from_the_total(): void
    {
        $hr = $this->hr();
        $employee = User::factory()->create();
        $this->grantOn($hr, $employee, '2026-07-01', '2028-06-30', 10);
        $usedUpId = $this->grantOn($hr, $employee, '2026-07-02', '2028-06-30', 4);
        $revokedId = $this->grantOn($hr, $employee, '2026-07-03', '2028-06-30', 5);
        PaidLeaveGrant::query()->findOrFail($usedUpId)->update(['used_days' => 4, 'remaining_days' => 0]);
        // 取消は最新の付与だけ可能なため、残日数0の付与の後に作った付与を取り消す。
        $this->actingAs($hr)->postJson("/api/paid-leave/grants/{$revokedId}/revoke")->assertOk();

        $balance = $this->actingAs($employee)->getJson('/api/leave/balance/mine')->assertOk();

        $this->assertEquals(10.0, $balance->json('data.paid.total_remaining_days'));
        $this->assertCount(1, $balance->json('data.paid.grants'));
        $this->assertSame('2026-07-01', $balance->json('data.paid.grants.0.granted_on'));
    }

    public function test_total_of_half_day_grants_has_no_float_rounding_error(): void
    {
        $hr = $this->hr();
        $employee = User::factory()->create();
        // 0.5 を3回足して1.5になること(小数1桁の丸めで誤差が出ない)。
        $this->grantOn($hr, $employee, '2026-07-01', '2028-06-30', 0.5);
        $this->grantOn($hr, $employee, '2026-07-02', '2028-06-30', 0.5);
        $this->grantOn($hr, $employee, '2026-07-03', '2028-06-30', 0.5);

        $this->assertSame(1.5, $this->actingAs($employee)->getJson('/api/leave/balance/mine')->json('data.paid.total_remaining_days'));
    }

    public function test_limited_token_with_leave_self_read_can_read_the_balance(): void
    {
        $hr = $this->hr();
        $employee = User::factory()->create();
        $this->grantOn($hr, $employee, '2026-07-01', '2028-06-30', 10);

        Sanctum::actingAs($employee, ['leave:self:read']);

        $this->getJson('/api/leave/balance/mine')
            ->assertOk()
            ->assertJsonPath('data.paid.total_remaining_days', 10);
    }

    public function test_token_without_leave_self_read_is_forbidden(): void
    {
        $employee = User::factory()->create();

        Sanctum::actingAs($employee, ['profile:self:read']);

        $this->getJson('/api/leave/balance/mine')->assertForbidden();
    }

    public function test_the_old_paid_leave_balance_endpoint_is_removed(): void
    {
        $employee = User::factory()->create();

        $this->actingAs($employee)->getJson('/api/paid-leave/balance/mine')->assertNotFound();
    }

    public function test_grants_mine_still_returns_a_top_level_array(): void
    {
        $hr = $this->hr();
        $employee = User::factory()->create();
        $this->grantOn($hr, $employee, '2026-07-01', '2028-06-30', 10);
        $this->grantOn($hr, $employee, '2026-07-02', '2028-06-30', 5);

        $mine = $this->actingAs($employee)->getJson('/api/paid-leave/grants/mine')->assertOk();

        $this->assertIsArray($mine->json());
        $this->assertArrayNotHasKey('data', $mine->json());
        $this->assertCount(2, $mine->json());
    }
}
