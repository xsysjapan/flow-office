<?php

namespace Tests\Feature\PaidLeaveAccount;

use App\Domain\PaidLeaveSchedule\Commands\CreatePaidLeaveGrantRule;
use App\Domain\PaidLeaveSchedule\Commands\DeletePaidLeaveGrantRule;
use App\Domain\PaidLeaveSchedule\Commands\PublishPaidLeaveGrantPolicyVersion;
use App\Domain\PaidLeaveSchedule\Commands\PublishProportionalGrantPolicyVersion;
use App\Domain\PaidLeaveSchedule\Commands\UpdatePaidLeaveGrantRule;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\AssertsSingleTopLevelCommand;
use Tests\Support\CreatesPaidLeaveGrants;
use Tests\TestCase;

/**
 * 有給の付与ルール・法定の付与表の管理APIは、1回の呼び出しで1つのCommandだけをdispatchする
 * (ルート CLAUDE.md 原則17。Controllerは検査・Reactorの発行を持たない)。
 */
class PaidLeaveGrantRuleEntryPointTest extends TestCase
{
    use AssertsSingleTopLevelCommand;
    use CreatesPaidLeaveGrants;
    use RefreshDatabase;

    private function admin(): User
    {
        $admin = User::factory()->create();
        $this->assignRole($admin, Role::query()->create(['code' => Role::HR_STAFF, 'name' => '人事担当者']));

        return $admin;
    }

    public function test_storing_a_rule_dispatches_one_create_command(): void
    {
        $admin = $this->admin();
        $bus = $this->recordCommands();

        $this->actingAs($admin)->postJson('/api/paid-leave/grant-rules', [
            'name' => '全社員',
            'steps' => [['continuous_service_months' => 6, 'grant_days' => 10]],
        ])->assertCreated();

        $this->assertSingleTopLevelCommand($bus, CreatePaidLeaveGrantRule::class);
    }

    public function test_updating_a_rule_dispatches_one_update_command(): void
    {
        $admin = $this->admin();
        $ruleId = $this->createPaidLeaveGrantRule(['name' => '全社員']);
        $bus = $this->recordCommands();

        $this->actingAs($admin)->putJson("/api/paid-leave/grant-rules/{$ruleId}", [
            'name' => '変更後',
            'steps' => [],
        ])->assertOk();

        $this->assertSingleTopLevelCommand($bus, UpdatePaidLeaveGrantRule::class);
    }

    public function test_destroying_a_rule_dispatches_one_delete_command(): void
    {
        $admin = $this->admin();
        $ruleId = $this->createPaidLeaveGrantRule(['is_active' => false]);
        $bus = $this->recordCommands();

        $this->actingAs($admin)->deleteJson("/api/paid-leave/grant-rules/{$ruleId}")->assertNoContent();

        $this->assertSingleTopLevelCommand($bus, DeletePaidLeaveGrantRule::class);
    }

    public function test_storing_a_normal_policy_version_dispatches_one_publish_command(): void
    {
        $admin = $this->admin();
        $bus = $this->recordCommands();

        $this->actingAs($admin)->postJson('/api/paid-leave/grant-policies', [
            'rows' => [['continuous_service_months' => 6, 'grant_days' => 10]],
        ])->assertCreated();

        $this->assertSingleTopLevelCommand($bus, PublishPaidLeaveGrantPolicyVersion::class);
    }

    public function test_storing_a_proportional_policy_version_dispatches_one_publish_command(): void
    {
        $admin = $this->admin();
        $bus = $this->recordCommands();

        $this->actingAs($admin)->postJson('/api/paid-leave/proportional-grant-policies', [
            'rows' => [['weekly_scheduled_days_category' => '4', 'continuous_service_months' => 6, 'grant_days' => 7]],
        ])->assertCreated();

        $this->assertSingleTopLevelCommand($bus, PublishProportionalGrantPolicyVersion::class);
    }
}
