<?php

namespace Tests\Feature\Integration;

use App\Models\IntegrationClientType;
use App\Models\IntegrationScopeType;
use App\Models\Role;
use App\Models\User;
use App\Queries\Integration\GrantableScopesQuery;
use Database\Seeders\AccessControlSeeder;
use Database\Seeders\UserManagementSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * GET /users/me/integrations/grantable-scopes(本人が個人トークンに付与できるスコープの一覧)。
 * 一覧の判定は発行・拡大の拒否と同じ `McpLinkScopePolicy::accessViolations` を使う。
 * 本番の認可境界(Feature・Permissionのカタログ)で確かめるため、互換モードを切って seed する。
 * 根拠: docs/changesets/20261224-hide-ungrantable-scopes(決定2・受け入れ条件1・2)。
 */
class GrantableScopesTest extends TestCase
{
    use RefreshDatabase;

    private const APPROVAL_SCOPES = [
        IntegrationScopeType::APPROVALS_SELF_READ,
        IntegrationScopeType::APPROVALS_SELF_DECIDE,
    ];

    protected function setUp(): void
    {
        parent::setUp();

        // 本番の認可境界を使う(レガシーテスト用の互換スイッチを切る)。
        config(['access_control.allow_unconfigured_catalog' => false]);
        $this->seed([UserManagementSeeder::class, AccessControlSeeder::class]);
    }

    /** 承認権限もFeatureも持たない一般社員。 */
    private function employee(): User
    {
        return User::factory()->create();
    }

    /**
     * 承認権限(approval.execute)とFeature workflow.requests を持つ社員。
     * テストの役割割当は、Featureを会社の割当として付ける(BACKOFFICE_STAFFにはworkflow.requestsが無いためHR_STAFFを使う)。
     */
    private function approver(): User
    {
        $user = User::factory()->create();
        $this->assignRole($user, Role::query()->where('code', Role::HR_STAFF)->firstOrFail());

        return $user;
    }

    private function admin(): User
    {
        $user = User::factory()->create();
        $this->assignRole($user, Role::query()->where('code', Role::ADMIN)->firstOrFail());

        return $user;
    }

    /** 会社のFeatureを外す(どの組織にも割り当てない)。 */
    private function withoutFeature(string $code): void
    {
        $featureId = DB::table('features')->where('code', $code)->value('id');
        DB::table('group_feature_assignments')->where('feature_id', $featureId)->delete();
    }

    /** @return list<string> */
    private function grantableFor(User $user): array
    {
        $this->actingAs($user);

        return $this->getJson('/api/users/me/integrations/grantable-scopes')
            ->assertOk()
            ->json('data');
    }

    /**
     * 一覧に含まれるスコープは発行して201になり、含まれないスコープは発行して422になる(受け入れ条件2)。
     */
    private function assertListMatchesIssuing(User $user): void
    {
        $grantable = $this->grantableFor($user);

        foreach (IntegrationScopeType::values() as $scope) {
            $this->actingAs($user);
            $response = $this->postJson('/api/users/me/integrations', [
                'client_type' => IntegrationClientType::API_CLIENT,
                'client_name' => '個人トークン',
                'scopes' => [$scope],
            ]);

            if (in_array($scope, $grantable, true)) {
                $response->assertCreated();
            } else {
                $response->assertStatus(422)->assertJsonValidationErrors(['scopes']);
            }
        }
    }

    public function test_an_employee_without_approval_permission_does_not_get_the_approval_scopes(): void
    {
        $grantable = $this->grantableFor($this->employee());

        foreach (self::APPROVAL_SCOPES as $scope) {
            $this->assertNotContains($scope, $grantable);
        }
        $this->assertContains(IntegrationScopeType::PROFILE_SELF_READ, $grantable);
    }

    public function test_an_approver_gets_the_approval_scopes(): void
    {
        $grantable = $this->grantableFor($this->approver());

        foreach (self::APPROVAL_SCOPES as $scope) {
            $this->assertContains($scope, $grantable);
        }
    }

    public function test_an_administrator_gets_the_scopes_the_administrator_is_permitted(): void
    {
        $grantable = $this->grantableFor($this->admin());

        // 管理者ロールは承認権限を持つ。Featureは会社の割当で決まる(一覧は割当どおりに返す)。
        foreach (self::APPROVAL_SCOPES as $scope) {
            $this->assertContains($scope, $grantable);
        }
        $this->assertContains(IntegrationScopeType::PROFILE_SELF_READ, $grantable);
        $this->assertSame(array_values(array_unique($grantable)), $grantable);
        $this->assertSame([], array_diff($grantable, IntegrationScopeType::values()));
    }

    public function test_a_company_without_a_feature_does_not_offer_the_scopes_of_that_feature(): void
    {
        $approver = $this->approver();
        // 役割の割当が会社のFeatureを付けるため、割当の後に外す。
        $this->withoutFeature('workflow.requests');

        $grantable = $this->grantableFor($approver);

        // 承認権限はあるが会社にFeature workflow.requests が無い。承認のスコープは出さない。
        foreach (self::APPROVAL_SCOPES as $scope) {
            $this->assertNotContains($scope, $grantable);
        }
        // Featureを要求しないスコープは残る(対照)。
        $this->assertContains(IntegrationScopeType::APPROVER_SEARCH, $grantable);
    }

    public function test_the_list_matches_what_issuing_accepts_for_every_scope(): void
    {
        $this->assertListMatchesIssuing($this->employee());
        $this->assertListMatchesIssuing($this->approver());
        $this->assertListMatchesIssuing($this->admin());
    }

    public function test_the_list_matches_what_issuing_accepts_when_the_company_lacks_a_feature(): void
    {
        $approver = $this->approver();
        $this->withoutFeature('workflow.requests');

        $this->assertListMatchesIssuing($approver);
    }

    public function test_the_query_returns_the_same_list_as_the_endpoint(): void
    {
        $approver = $this->approver();

        $this->assertSame($this->grantableFor($approver), app(GrantableScopesQuery::class)->forUser($approver));
    }

    public function test_an_unauthenticated_request_is_rejected(): void
    {
        $this->getJson('/api/users/me/integrations/grantable-scopes')->assertUnauthorized();
    }
}
