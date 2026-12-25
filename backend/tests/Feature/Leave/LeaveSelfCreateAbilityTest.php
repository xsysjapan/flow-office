<?php

namespace Tests\Feature\Leave;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\PaidLeaveAccount\Commands\GrantPaidLeave;
use App\Models\SystemSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\CompensatoryLeave\CompensatoryLeaveTestHelpers;
use Tests\Feature\ShiftSwap\ShiftSwapScheduleHelpers;
use Tests\Feature\SpecialLeave\SpecialLeaveTestHelpers;
use Tests\Support\CreatesSpecialLeaveTypes;
use Tests\Support\GrantsApprovalPermission;
use Tests\TestCase;

/**
 * 限定トークンの休暇の書き込み(申請・取消)は`leave:self:create`で通り、`leave:self:read`だけでは403のままであること
 * (変更セット 20261224-mcp-leave-requests 決定5・受け入れ条件8・9)。
 *
 * - 申請の入口は本文を空にして、認可の通過は422(検証)で確かめる(403ではない)。
 * - 取消は自分の申請(承認待ち)を実際に取り消し、`leave:self:create`だけで200になること、`leave:self:read`だけで403になることを確かめる。
 *   申請の作成は通常のトークン(全権限)で行う。種別ごとに別のテストにするのは、振替と代休が同じ月(8月)を使うため。
 */
class LeaveSelfCreateAbilityTest extends TestCase
{
    use CompensatoryLeaveTestHelpers;
    use CreatesSpecialLeaveTypes;
    use GrantsApprovalPermission;
    use RefreshDatabase;
    use ShiftSwapScheduleHelpers;
    use SpecialLeaveTestHelpers;

    /** @return list<string> */
    private static function createPaths(): array
    {
        return [
            '/api/paid-leave/requests',
            '/api/paid-leave/requests/workflow',
            '/api/special-leave/requests',
            '/api/special-leave/requests/workflow',
            '/api/compensatory-leave/requests',
            '/api/compensatory-leave/requests/workflow',
            '/api/shift-swap/requests',
            '/api/shift-swap/requests/workflow',
        ];
    }

    public function test_leave_creation_is_forbidden_with_only_leave_self_read(): void
    {
        Sanctum::actingAs(User::factory()->create(), ['leave:self:read', 'profile:self:read']);

        foreach (self::createPaths() as $path) {
            $this->postJson($path, [])->assertForbidden();
        }
    }

    public function test_leave_creation_passes_the_ability_with_leave_self_create(): void
    {
        Sanctum::actingAs(User::factory()->create(), ['leave:self:create', 'profile:self:read']);

        foreach (self::createPaths() as $path) {
            // 認可は通り、本文の検証で422になる(403ではない)。
            $this->postJson($path, [])->assertUnprocessable();
        }
    }

    public function test_paid_leave_cancellation_passes_with_leave_self_create_and_is_forbidden_with_only_read(): void
    {
        [$employee, $approver] = [User::factory()->create(), $this->createApprover()];
        SystemSetting::current()->update(['paid_leave_requires_approval' => true]);
        app(CommandBus::class)->dispatch(new GrantPaidLeave($employee->id, '2025-07-01', '2027-06-30', 10.0, null));
        $this->makeCompensatoryWorkingDayShift($employee, $this->makeCompensatoryWorkStyle(), '2026-09-10');
        $id = $this->actingAs($employee)->postJson('/api/paid-leave/requests/workflow', [
            'target_date' => '2026-09-10', 'leave_type' => 'full', 'approver_user_id' => $approver->id,
        ])->assertCreated()->json('id');

        $this->assertCancelAbility($employee, "/api/paid-leave/requests/{$id}/cancel");
    }

    public function test_special_leave_cancellation_passes_with_leave_self_create_and_is_forbidden_with_only_read(): void
    {
        [$employee, $approver] = [User::factory()->create(), $this->createApprover()];
        SystemSetting::current()->update(['special_leave_requires_approval' => true]);
        $type = $this->createSpecialLeaveType(['name' => '誕生日休暇', 'is_active' => true]);
        $this->grantSpecialLeave([
            'user_id' => $employee->id, 'special_leave_type_id' => $type->id,
            'granted_on' => '2025-07-01', 'expires_on' => '2027-06-30', 'granted_days' => 10,
        ]);
        $this->makeCompensatoryWorkingDayShift($employee, $this->makeCompensatoryWorkStyle(), '2026-09-10');
        $id = $this->actingAs($employee)->postJson('/api/special-leave/requests/workflow', [
            'special_leave_type_id' => $type->id, 'target_date' => '2026-09-10', 'leave_type' => 'full', 'approver_user_id' => $approver->id,
        ])->assertCreated()->json('id');

        $this->assertCancelAbility($employee, "/api/special-leave/requests/{$id}/cancel");
    }

    public function test_compensatory_leave_cancellation_passes_with_leave_self_create_and_is_forbidden_with_only_read(): void
    {
        $employee = User::factory()->create();
        $approver = $this->createApprover();
        $this->holidayWorkGrantedAndConfirmed($employee);
        $id = $this->requestCompensatoryLeave($employee, $approver, '2026-09-10');

        $this->assertCancelAbility($employee, "/api/compensatory-leave/requests/{$id}/cancel");
    }

    public function test_shift_swap_cancellation_passes_with_leave_self_create_and_is_forbidden_with_only_read(): void
    {
        $employee = User::factory()->create();
        $approver = $this->createApprover();
        SystemSetting::current()->update(['shift_swap_requires_approval' => true]);
        $this->swapWeek($employee, $this->swapWorkStyle());
        $id = $this->actingAs($employee)->postJson('/api/shift-swap/requests/workflow', [
            'target_date' => '2026-08-16', 'substitute_date' => '2026-08-12', 'approver_user_id' => $approver->id,
        ])->assertCreated()->json('id');

        $this->assertCancelAbility($employee, "/api/shift-swap/requests/{$id}/cancel");
    }

    /** 読み取りだけのトークンは403(取消の前に確かめる)。作成のみのトークンは取消が通る(200)。 */
    private function assertCancelAbility(User $employee, string $path): void
    {
        Sanctum::actingAs($employee, ['leave:self:read', 'profile:self:read']);
        $this->postJson($path)->assertForbidden();

        Sanctum::actingAs($employee, ['leave:self:create', 'profile:self:read']);
        $this->postJson($path)->assertOk();
    }
}
