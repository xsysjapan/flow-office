<?php

namespace Tests\Feature\Leave;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\PaidLeaveAccount\Commands\GrantPaidLeave;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\CompensatoryLeave\CompensatoryLeaveTestHelpers;
use Tests\Feature\SpecialLeave\SpecialLeaveTestHelpers;
use Tests\Support\CreatesSpecialLeaveTypes;
use Tests\TestCase;
use Tests\Support\GrantsApprovalPermission;

/**
 * 休暇3種の申請の個別取得(GET /{prefix}/requests/{id})のFeatureテスト。
 * 本人の申請は200、他人の申請と存在しないIDは404(存在を知らせない)、ability:leave:self:read が無いトークンは403。
 */
class LeaveRequestShowTest extends TestCase
{
    use GrantsApprovalPermission;
    use CompensatoryLeaveTestHelpers;
    use CreatesSpecialLeaveTypes;
    use RefreshDatabase;
    use SpecialLeaveTestHelpers;

    private const DATES = ['2026-08-10', '2026-08-11', '2026-08-12'];

    private const PREFIXES = [
        'paid' => 'paid-leave',
        'special' => 'special-leave',
        'compensatory' => 'compensatory-leave',
    ];

    private User $employee;

    private User $other;

    private User $approver;

    protected function setUp(): void
    {
        parent::setUp();

        $this->employee = User::factory()->create();
        $this->other = User::factory()->create();
        $this->approver = $this->createApprover();
        $workStyle = $this->makeCompensatoryWorkStyle();
        foreach (['2026-07-31', '2026-08-10', '2026-08-11', '2026-08-12', '2026-08-14'] as $date) {
            $this->makeCompensatoryWorkingDayShift($this->employee, $workStyle, $date);
        }
        app(CommandBus::class)->dispatch(new GrantPaidLeave($this->employee->id, '2025-07-01', '2027-06-30', 10.0, null));
    }

    public function test_paid_leave_request_can_be_fetched_by_its_owner_only(): void
    {
        $this->assertShowRules('paid');
    }

    public function test_special_leave_request_can_be_fetched_by_its_owner_only(): void
    {
        $this->assertShowRules('special');
    }

    public function test_compensatory_leave_request_can_be_fetched_by_its_owner_only(): void
    {
        $this->assertShowRules('compensatory');
    }

    public function test_paid_leave_show_returns_the_same_shape_as_the_list_item(): void
    {
        $id = $this->createRequest('paid');

        $response = $this->actingAs($this->employee)->getJson("/api/paid-leave/requests/{$id}")->assertOk()
            ->assertJsonPath('id', $id)->assertJsonPath('status', 'submitted')
            ->assertJsonPath('dates', self::DATES)->assertJsonPath('reason', '私用のため')
            ->assertJsonPath('user.id', $this->employee->id);
        $this->assertNotNull($response->json('workflow_request_id'));
    }

    public function test_show_route_does_not_shadow_the_static_mine_route(): void
    {
        $this->createRequest('paid');

        $this->actingAs($this->employee)->getJson('/api/paid-leave/requests/mine')->assertOk()->assertJsonStructure(['data', 'links', 'meta']);
    }

    /** 本人200・他人404・存在しないID404・権限なし(ability:leave:self:read が無いトークン)403。 */
    private function assertShowRules(string $kind): void
    {
        $prefix = self::PREFIXES[$kind];
        $id = $this->createRequest($kind);
        $url = "/api/{$prefix}/requests/{$id}";

        $this->actingAs($this->employee)->getJson($url)->assertOk()->assertJsonPath('id', $id);
        $this->actingAs($this->other)->getJson($url)->assertNotFound();
        $this->actingAs($this->employee)->getJson("/api/{$prefix}/requests/".(string) Str::uuid())->assertNotFound();

        // actingAs()で解決したユーザーがテスト内に残るため、ガードを捨ててからBearerトークンだけで呼ぶ。
        $this->app['auth']->forgetGuards();
        $tokenWithoutLeaveRead = $this->employee->createToken('no-leave', ['other:ability'])->plainTextToken;
        $this->withToken($tokenWithoutLeaveRead)->getJson($url)->assertForbidden();
    }

    /** 承認が必要な設定で休暇を申請し、申請IDを返す(申請中のまま)。 */
    private function createRequest(string $kind): string
    {
        if ($kind === 'paid') {
            return $this->actingAs($this->employee)->postJson('/api/paid-leave/requests/workflow', [
                'dates' => self::DATES, 'leave_type' => 'full', 'approver_user_id' => $this->approver->id, 'reason' => '私用のため',
            ])->assertCreated()->json('id');
        }

        if ($kind === 'special') {
            $type = $this->createSpecialLeaveType(['name' => '誕生日休暇', 'is_active' => true, 'requires_grant' => true]);
            $this->grantSpecialLeave(['user_id' => $this->employee->id, 'special_leave_type_id' => $type->id, 'granted_on' => '2025-07-01', 'expires_on' => '2027-06-30', 'granted_days' => 10]);

            return $this->actingAs($this->employee)->postJson('/api/special-leave/requests/workflow', [
                'special_leave_type_id' => $type->id, 'dates' => self::DATES, 'leave_type' => 'full',
                'approver_user_id' => $this->approver->id, 'reason' => '慶事のため',
            ])->assertCreated()->json('id');
        }

        $this->holidayWorkGrantedAndConfirmed($this->employee);

        return $this->requestCompensatoryLeave($this->employee, $this->approver, '2026-09-10');
    }
}
