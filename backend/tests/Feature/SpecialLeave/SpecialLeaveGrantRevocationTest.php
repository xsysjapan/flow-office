<?php

namespace Tests\Feature\SpecialLeave;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\SpecialLeaveAccount\Commands\ConfirmSpecialLeaveUsage;
use App\Domain\SpecialLeaveAccount\Commands\DesignateSpecialLeaveUsage;
use App\Models\Role;
use App\Models\SpecialLeaveGrant;
use App\Models\SpecialLeaveType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Support\CreatesSpecialLeaveTypes;

/**
 * 管理者による特別休暇付与の取消。PaidLeaveGrantRevocationTestと同じ考え方。
 */
class SpecialLeaveGrantRevocationTest extends TestCase
{
    use CreatesSpecialLeaveTypes;

    use RefreshDatabase;

    private function grantFor(User $hr, User $employee): string
    {
        $type = $this->createSpecialLeaveType(['name' => '慶弔休暇', 'is_active' => true, 'requires_grant' => true]);

        return $this->actingAs($hr)->postJson('/api/special-leave/grants', [
            'user_id' => $employee->id,
            'special_leave_type_id' => $type->id,
            'granted_on' => '2026-07-01',
            'granted_days' => 5,
            'grant_reason' => '慶弔',
        ])->assertCreated()->json('id');
    }

    public function test_hr_staff_can_revoke_an_unused_grant(): void
    {
        $hr = User::factory()->create();
        $this->assignRole($hr, Role::query()->create(['code' => Role::HR_STAFF, 'name' => '人事担当者']));
        $employee = User::factory()->create();

        $grantId = $this->grantFor($hr, $employee);

        $response = $this->actingAs($hr)->postJson("/api/special-leave/grants/{$grantId}/revoke", [
            'reason' => '入力誤り',
        ]);

        $response->assertOk();
        $this->assertSame('revoked', $response->json('status'));
        $this->assertSame('revoked', SpecialLeaveGrant::query()->findOrFail($grantId)->status);
    }

    public function test_revoking_a_grant_sets_its_remaining_days_to_zero(): void
    {
        $hr = User::factory()->create();
        $this->assignRole($hr, Role::query()->create(['code' => Role::HR_STAFF, 'name' => '人事担当者']));
        $employee = User::factory()->create();

        $grantId = $this->grantFor($hr, $employee);
        $this->assertEquals(5.0, (float) SpecialLeaveGrant::query()->findOrFail($grantId)->remaining_days);

        $this->actingAs($hr)->postJson("/api/special-leave/grants/{$grantId}/revoke")->assertOk();

        $grant = SpecialLeaveGrant::query()->findOrFail($grantId);
        $this->assertSame('revoked', $grant->status);
        $this->assertEquals(0.0, (float) $grant->remaining_days);
    }

    public function test_my_grants_hides_a_revoked_grant_while_the_admin_list_still_shows_it(): void
    {
        $hr = User::factory()->create();
        $this->assignRole($hr, Role::query()->create(['code' => Role::HR_STAFF, 'name' => '人事担当者']));
        $employee = User::factory()->create();
        $type = $this->createSpecialLeaveType(['name' => '慶弔休暇', 'is_active' => true, 'requires_grant' => true]);

        $grant = fn (string $grantedOn): string => $this->actingAs($hr)->postJson('/api/special-leave/grants', [
            'user_id' => $employee->id,
            'special_leave_type_id' => $type->id,
            'granted_on' => $grantedOn,
            'granted_days' => 5,
            'grant_reason' => '慶弔',
        ])->assertCreated()->json('id');

        $grant('2026-07-01');
        $latestGrantId = $grant('2026-07-02');

        $this->actingAs($hr)->postJson("/api/special-leave/grants/{$latestGrantId}/revoke")->assertOk();

        $mine = $this->actingAs($employee)->getJson('/api/special-leave/grants/mine');
        $mine->assertOk();
        $this->assertCount(1, $mine->json());
        $this->assertSame('2026-07-01', $mine->json()[0]['granted_on']);

        $adminList = $this->actingAs($hr)->getJson("/api/special-leave/grants/user/{$employee->id}")->assertOk()->json();
        $this->assertCount(2, $adminList);
        $this->assertSame('revoked', collect($adminList)->firstWhere('granted_on', '2026-07-02')['status']);
    }

    public function test_my_grants_hides_a_grant_with_no_remaining_days(): void
    {
        $hr = User::factory()->create();
        $this->assignRole($hr, Role::query()->create(['code' => Role::HR_STAFF, 'name' => '人事担当者']));
        $employee = User::factory()->create();
        $type = $this->createSpecialLeaveType(['name' => '慶弔休暇', 'is_active' => true, 'requires_grant' => true]);

        $grant = fn (string $grantedOn): string => $this->actingAs($hr)->postJson('/api/special-leave/grants', [
            'user_id' => $employee->id,
            'special_leave_type_id' => $type->id,
            'granted_on' => $grantedOn,
            'granted_days' => 5,
            'grant_reason' => '慶弔',
        ])->assertCreated()->json('id');

        $grant('2026-07-01');
        $usedUpGrantId = $grant('2026-07-02');
        SpecialLeaveGrant::query()->findOrFail($usedUpGrantId)->update(['used_days' => 5, 'remaining_days' => 0]);

        $mine = $this->actingAs($employee)->getJson('/api/special-leave/grants/mine')->assertOk();
        $this->assertCount(1, $mine->json());
        $this->assertSame('2026-07-01', $mine->json()[0]['granted_on']);
    }

    public function test_revocation_is_blocked_once_any_days_have_been_used(): void
    {
        $hr = User::factory()->create();
        $this->assignRole($hr, Role::query()->create(['code' => Role::HR_STAFF, 'name' => '人事担当者']));
        $employee = User::factory()->create();

        $grantId = $this->grantFor($hr, $employee);

        // 1日消化する(申請に対応する消化記録を作り、付与へ充当する。特別休暇口座のコマンドで記録する)。
        $requestId = (string) Str::uuid();
        $typeId = (string) SpecialLeaveType::query()->value('id');
        $commandBus = app(CommandBus::class);
        $commandBus->dispatch(new DesignateSpecialLeaveUsage(
            userId: (string) $employee->id,
            requestId: $requestId,
            specialLeaveTypeId: $typeId,
            usedOn: '2026-08-10',
            usageType: 'full',
            usedDays: 1.0,
            usedMinutes: null,
        ));
        $commandBus->dispatch(new ConfirmSpecialLeaveUsage(
            userId: (string) $employee->id,
            requestId: $requestId,
            requiresGrant: true,
        ));
        $this->assertEquals(1.0, (float) SpecialLeaveGrant::query()->findOrFail($grantId)->used_days);

        $this->actingAs($hr)->postJson("/api/special-leave/grants/{$grantId}/revoke")->assertStatus(422);
        $this->assertSame('active', SpecialLeaveGrant::query()->findOrFail($grantId)->status);
    }
}
