<?php

namespace Tests\Feature\Leave;

use App\Models\Role;
use App\Models\SpecialLeaveGrant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CreatesSpecialLeaveTypes;
use Tests\TestCase;

/**
 * 限定トークン(連携のスコープ)で、休暇の本人向けGETが使えること、書き込み系・管理系は使えないままであること、
 * 他人の休暇データが返らないことを確かめる(変更セット 20261221-my-overview-and-leave-coverage 段階1 §3.1(1)・§3.2)。
 */
class LeaveSelfReadAbilityTest extends TestCase
{
    use CreatesSpecialLeaveTypes;
    use RefreshDatabase;

    /** 本人向けGET(leave:self:read で200)。 */
    private const SELF_READ_PATHS = [
        '/special-leave/types',
        '/special-leave/grants/mine',
        '/special-leave/requests/mine',
        '/special-leave/history/mine',
        '/compensatory-leave/grants/mine',
        '/compensatory-leave/requests/mine',
        '/compensatory-leave/history/mine',
        '/shift-swap/requests/mine',
        '/leave/balance/mine',
    ];

    /**
     * 書き込み系・管理系(leave:self:read があっても403のまま)。
     * 存在しないIDを路由に入れると、モデル結合(404)が認可より先に働くため、結合の無い経路か実在するIDを使う。
     *
     * @return list<array{0: string, 1: string}>
     */
    private static function notSelfReadRoutes(): array
    {
        return [
            ['POST', '/special-leave/types'],
            ['GET', '/special-leave/grant-rules'],
            ['GET', '/special-leave/grants/user/{employee}'],
            ['GET', '/special-leave/history/user/{employee}'],
            ['POST', '/special-leave/grants'],
            ['POST', '/special-leave/grants/bulk'],
            ['POST', '/special-leave/requests'],
            ['POST', '/special-leave/grants/{specialGrant}/revoke'],
            ['POST', '/compensatory-leave/requests'],
            ['GET', '/compensatory-leave/grants/user/{employee}'],
            ['POST', '/compensatory-leave/grants'],
            ['POST', '/shift-swap/requests'],
            ['POST', '/shift-swap/requests/workflow'],
        ];
    }

    private function hr(): User
    {
        $hr = User::factory()->create();
        $this->assignRole($hr, Role::query()->create(['code' => Role::HR_STAFF, 'name' => '人事担当者']));

        return $hr;
    }

    /** 本人の特別休暇の付与を1件作る(人事担当者がAPIで付与する)。 */
    private function specialGrantFor(User $employee): SpecialLeaveGrant
    {
        $type = $this->createSpecialLeaveType(['name' => '慶弔休暇']);
        $id = $this->actingAs($this->hr())->postJson('/api/special-leave/grants', [
            'user_id' => $employee->id,
            'special_leave_type_id' => $type->id,
            'granted_on' => '2026-07-01',
            'expires_on' => '2028-06-30',
            'granted_days' => 2,
            'grant_reason' => '付与',
        ])->assertCreated()->json('id');

        return SpecialLeaveGrant::query()->findOrFail($id);
    }

    public function test_limited_token_with_leave_self_read_gets_200_on_every_self_read_endpoint(): void
    {
        $employee = User::factory()->create();
        $this->specialGrantFor($employee);
        Sanctum::actingAs($employee, ['leave:self:read', 'profile:self:read']);

        foreach (self::SELF_READ_PATHS as $path) {
            $this->getJson('/api'.$path)->assertOk();
        }
    }

    public function test_limited_token_without_leave_self_read_gets_403_on_every_self_read_endpoint(): void
    {
        $employee = User::factory()->create();
        Sanctum::actingAs($employee, ['profile:self:read', 'attendance:self:read']);

        foreach (self::SELF_READ_PATHS as $path) {
            $this->getJson('/api'.$path)->assertForbidden();
        }
    }

    public function test_write_and_admin_endpoints_stay_forbidden_even_with_leave_self_read(): void
    {
        $employee = User::factory()->create();
        $specialGrant = $this->specialGrantFor($employee);
        Sanctum::actingAs($employee, ['leave:self:read', 'profile:self:read']);

        $replace = [
            '{employee}' => $employee->id,
            '{specialGrant}' => $specialGrant->id,
        ];

        foreach (self::notSelfReadRoutes() as [$method, $path]) {
            $url = '/api'.strtr($path, $replace);
            $response = $method === 'GET' ? $this->getJson($url) : $this->postJson($url, []);
            $this->assertSame(403, $response->getStatusCode(), "{$method} {$url} should be 403 for leave:self:read only, got ".$response->getStatusCode());
        }
    }

    public function test_the_self_read_endpoints_return_only_the_callers_own_data(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $this->specialGrantFor($owner);

        Sanctum::actingAs($other, ['leave:self:read', 'profile:self:read']);

        $this->getJson('/api/special-leave/grants/mine')->assertOk()->assertExactJson([]);
        $this->getJson('/api/compensatory-leave/grants/mine')->assertOk()->assertExactJson([]);
        $balance = $this->getJson('/api/leave/balance/mine')->assertOk()->json('data');
        $this->assertEquals(0.0, $balance['paid']['total_remaining_days']);
        $this->assertEquals(0.0, $balance['special'][0]['total_remaining_days']);
        $this->assertSame([], $balance['special'][0]['grants']);
    }

    public function test_the_shift_swap_show_returns_404_for_a_request_that_is_not_the_callers(): void
    {
        $other = User::factory()->create();
        Sanctum::actingAs($other, ['leave:self:read', 'profile:self:read']);

        // 存在しない申請・他人の申請はどちらも404(存在を知らせない)。
        $this->getJson('/api/shift-swap/requests/00000000-0000-0000-0000-000000000000')->assertNotFound();
    }
}
