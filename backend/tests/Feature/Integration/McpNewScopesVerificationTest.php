<?php

namespace Tests\Feature\Integration;

use App\Domain\Integration\Services\McpLinkScopePolicy;
use App\Domain\Integration\Support\ApplicationClientState;
use App\Models\IntegrationScopeType;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\AccessControlSeeder;
use Database\Seeders\UserManagementSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\GrantsApprovalPermission;
use Tests\TestCase;

/**
 * 承認・打刻訂正のスコープ(変更セット 20261224-mcp-approvals 決定2、20261224-punch-time-specified 決定9)の登録と、
 * 信頼していないOAuth2クライアントには更新系を許可しない既存規則(McpLinkScopePolicy::violations)への従い方を確かめる。
 */
class McpNewScopesVerificationTest extends TestCase
{
    use GrantsApprovalPermission;
    use RefreshDatabase;

    /** @return list<string> */
    private function client(bool $trusted): ApplicationClientState
    {
        return new ApplicationClientState('client-1', 'Claude', [], false, $trusted, $trusted ? 'rule' : 'none', [], false, 'rotate');
    }

    private function unverifiedMessages(array $messages): array
    {
        return array_values(array_filter($messages, fn (string $message) => str_contains($message, '信頼していない')));
    }

    public function test_the_three_new_scopes_are_in_the_catalog(): void
    {
        $values = IntegrationScopeType::values();

        $this->assertContains('attendance:self:punch_correct', $values);
        $this->assertContains('approvals:self:read', $values);
        $this->assertContains('approvals:self:decide', $values);
    }

    public function test_the_punch_correction_and_the_decision_scopes_are_write_scopes_and_the_read_scope_is_not(): void
    {
        $this->assertTrue(McpLinkScopePolicy::isWrite('attendance:self:punch_correct'));
        $this->assertTrue(McpLinkScopePolicy::isWrite('approvals:self:decide'));
        $this->assertFalse(McpLinkScopePolicy::isWrite('approvals:self:read'));
    }

    public function test_the_labels_are_described_for_the_consent_screen(): void
    {
        $items = collect(app(McpLinkScopePolicy::class)->describe([
            'attendance:self:punch_correct',
            'approvals:self:read',
            'approvals:self:decide',
            'leave:self:create',
        ]))->keyBy('key');

        $this->assertSame('自分の打刻を訂正・削除する', $items['attendance:self:punch_correct']['label']);
        $this->assertSame('自分が承認者の申請を閲覧する', $items['approvals:self:read']['label']);
        $this->assertSame('自分が承認者の申請を承認・差戻し・却下する', $items['approvals:self:decide']['label']);
        $this->assertSame('自分の休暇(有給・特別休暇・代休・振替休日)を申請・取消する', $items['leave:self:create']['label']);
        $this->assertTrue($items['approvals:self:decide']['write']);
        $this->assertFalse($items['approvals:self:read']['write']);
    }

    public function test_the_punch_correction_scope_needs_the_attendance_update_permission_and_the_attendance_entry_feature(): void
    {
        // 本番の認可境界(Feature・Permissionのカタログ)で確かめるため、互換モードを切って seed する。
        config(['access_control.allow_unconfigured_catalog' => false]);
        $this->seed([UserManagementSeeder::class, AccessControlSeeder::class]);
        $scope = IntegrationScopeType::ATTENDANCE_SELF_PUNCH_CORRECT;
        $refusal = ["あなたの権限の範囲外のスコープが含まれています: {$scope}"];
        $policy = app(McpLinkScopePolicy::class);

        // attendance.update 権限が無い一般社員は選べない。
        $this->assertSame($refusal, $policy->accessViolations(User::factory()->create(), [$scope]));

        // 権限(ロール)とFeatureが揃う管理者は選べる。
        $admin = User::factory()->create();
        $this->assignRole($admin, Role::query()->where('code', Role::ADMIN)->firstOrFail());
        $this->assertSame([], $policy->accessViolations($admin, [$scope]));

        // 会社に attendance.entry が無ければ、権限があっても選べない。
        $featureId = DB::table('features')->where('code', 'attendance.entry')->value('id');
        DB::table('group_feature_assignments')->where('feature_id', $featureId)->delete();
        $this->assertSame($refusal, $policy->accessViolations($admin, [$scope]));
    }

    public function test_an_unverified_client_cannot_select_the_decision_or_punch_correction_scope(): void
    {
        $approver = $this->createApprover();
        $policy = app(McpLinkScopePolicy::class);

        foreach (['approvals:self:decide', 'attendance:self:punch_correct'] as $scope) {
            $messages = $policy->violations($approver, ['profile:self:read', $scope], ['profile:self:read', $scope], $this->client(false));

            $this->assertSame(
                ["信頼していないOAuth2クライアントには更新系のスコープを許可できません: {$scope}"],
                $this->unverifiedMessages($messages),
                $scope,
            );
        }
    }

    public function test_an_unverified_client_can_select_the_read_scope_for_approvals(): void
    {
        $approver = $this->createApprover();

        $messages = app(McpLinkScopePolicy::class)->violations(
            $approver,
            ['profile:self:read', 'approvals:self:read'],
            ['profile:self:read', 'approvals:self:read'],
            $this->client(false),
        );

        $this->assertSame([], $this->unverifiedMessages($messages));
    }

    public function test_a_verified_client_with_the_approval_permission_can_select_the_decision_scope(): void
    {
        $approver = $this->createApprover();

        $this->assertSame([], app(McpLinkScopePolicy::class)->violations(
            $approver,
            ['profile:self:read', 'approvals:self:read', 'approvals:self:decide'],
            ['profile:self:read', 'approvals:self:read', 'approvals:self:decide'],
            $this->client(true),
        ));
    }

    public function test_the_decision_scope_is_refused_for_a_user_without_the_approval_permission(): void
    {
        $user = User::factory()->create();

        $messages = app(McpLinkScopePolicy::class)->violations(
            $user,
            ['profile:self:read', 'approvals:self:decide'],
            ['profile:self:read', 'approvals:self:decide'],
            $this->client(true),
        );

        $this->assertNotEmpty($messages);
        $this->assertStringContainsString('approvals:self:decide', implode(' ', $messages));
    }
}
