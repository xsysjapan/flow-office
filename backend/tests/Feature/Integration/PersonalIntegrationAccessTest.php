<?php

namespace Tests\Feature\Integration;

use App\Models\ApplicationIntegration;
use App\Models\IntegrationClientType;
use App\Models\IntegrationScopeType;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\GrantsApprovalPermission;
use Tests\TestCase;

/**
 * 個人トークンの発行(POST /users/me/integrations)と許可する操作の変更(PATCH .../scopes)で、
 * 発行者本人の権限・Featureを満たさないスコープを422にする(許可画面と同じ判定。McpLinkScopePolicy::accessViolations)。
 *
 * 注: テストの`actingAs()`は承認タスクの基準割当を付けるため、権限なしの社員は`revokeApprovalBaseline()`で外してから操作する。
 */
class PersonalIntegrationAccessTest extends TestCase
{
    use GrantsApprovalPermission;
    use RefreshDatabase;

    private const DECIDE = IntegrationScopeType::APPROVALS_SELF_DECIDE;

    private const READ = IntegrationScopeType::ATTENDANCE_SELF_READ;

    /** 権限なし社員(承認の基準割当を外した状態)として振る舞う。 */
    private function actingAsEmployeeWithoutApproval(): User
    {
        $employee = User::factory()->create();
        $this->actingAs($employee);
        $this->revokeApprovalBaseline($employee);

        return $employee;
    }

    private function issue(array $scopes)
    {
        return $this->postJson('/api/users/me/integrations', [
            'client_type' => IntegrationClientType::API_CLIENT,
            'client_name' => '個人トークン',
            'scopes' => $scopes,
        ]);
    }

    private function scopesOf(string $integrationId): array
    {
        return ApplicationIntegration::query()->findOrFail($integrationId)->scopes()->pluck('scope')->all();
    }

    public function test_an_employee_without_approval_permission_cannot_issue_a_token_with_the_approval_scope(): void
    {
        $this->actingAsEmployeeWithoutApproval();

        $this->issue([self::DECIDE])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['scopes']);

        $this->assertSame(0, ApplicationIntegration::query()->count());
    }

    public function test_an_approver_can_issue_a_token_with_the_approval_scope(): void
    {
        $approver = User::factory()->create();
        $this->grantApprovalPermission($approver, 'global');
        $this->actingAs($approver);

        $this->issue([self::DECIDE])->assertCreated();
        $this->assertSame(1, ApplicationIntegration::query()->count());
    }

    public function test_an_out_of_permission_scope_is_rejected_even_when_mixed_with_allowed_scopes(): void
    {
        $this->actingAsEmployeeWithoutApproval();

        $this->issue([self::READ, self::DECIDE])->assertStatus(422);
        $this->assertSame(0, ApplicationIntegration::query()->count());
    }

    public function test_widening_the_scopes_to_an_out_of_permission_scope_is_rejected(): void
    {
        $employee = User::factory()->create();
        $this->actingAs($employee);
        $integrationId = $this->issue([self::READ])->assertCreated()->json('integration.id');
        $this->revokeApprovalBaseline($employee);

        $this->patchJson("/api/users/me/integrations/{$integrationId}/scopes", [
            'scopes' => [self::READ, self::DECIDE],
        ])->assertStatus(422)->assertJsonValidationErrors(['scopes']);

        $this->assertNotContains(self::DECIDE, $this->scopesOf($integrationId));
    }

    public function test_widening_the_scopes_to_the_approval_scope_is_allowed_for_an_approver(): void
    {
        $approver = User::factory()->create();
        $this->grantApprovalPermission($approver, 'global');
        $this->actingAs($approver);
        $integrationId = $this->issue([self::READ])->assertCreated()->json('integration.id');

        $this->patchJson("/api/users/me/integrations/{$integrationId}/scopes", [
            'scopes' => [self::READ, self::DECIDE],
        ])->assertOk();
        $this->assertContains(self::DECIDE, $this->scopesOf($integrationId));
    }

    public function test_narrowing_the_scopes_is_always_allowed(): void
    {
        $approver = User::factory()->create();
        $this->grantApprovalPermission($approver, 'global');
        $this->actingAs($approver);
        $integrationId = $this->issue([self::READ, self::DECIDE])->assertCreated()->json('integration.id');

        // 縮小(承認スコープを外す)は判定の対象外で常に200。
        $this->patchJson("/api/users/me/integrations/{$integrationId}/scopes", [
            'scopes' => [self::READ],
        ])->assertOk();
        $this->assertNotContains(self::DECIDE, $this->scopesOf($integrationId));
    }

    public function test_an_admin_is_not_allowed_to_widen_a_personal_token_to_the_approval_scope(): void
    {
        // 拡大は本人のみ(管理者は縮小のみ)。既存の判定が先に効く。
        $owner = User::factory()->create();
        $this->grantApprovalPermission($owner, 'global');
        $this->actingAs($owner);
        $integrationId = $this->issue([self::READ])->assertCreated()->json('integration.id');

        $admin = User::factory()->create();
        $this->assignRole($admin, Role::query()->create(['code' => Role::ADMIN, 'name' => '管理者']));
        $this->actingAs($admin);

        $this->patchJson("/api/users/me/integrations/{$integrationId}/scopes", [
            'scopes' => [self::READ, self::DECIDE],
        ])->assertForbidden();
    }
}
