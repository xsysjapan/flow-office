<?php

namespace Tests\Feature\Integration;

use App\Domain\AccessControl\AccessControlCatalog;
use App\Domain\AccessControl\Services\EffectiveAccessResolver;
use App\Domain\EventSourcing\CommandBus;
use App\Domain\Integration\Commands\RevokeIntegration;
use App\Domain\Integration\Support\IntegrationRevocationReason;
use App\Models\ApplicationIntegration;
use App\Models\IntegrationClientType;
use App\Models\IntegrationScopeType;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\AccessControlSeeder;
use Database\Seeders\UserManagementSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

/**
 * 管理者の全社員の連携一覧(`GET /integrations`・権限`integration.manage`)。changeset 20261224-admin-integration-delete 決定3・§5。
 */
class AdminIntegrationListTest extends TestCase
{
    use RefreshDatabase;

    /** 権限 integration.manage を持つ管理者(TestCase::assignRoleのADMIN)。 */
    private function admin(): User
    {
        $admin = User::factory()->create(['name' => '管理 太郎', 'employee_number' => 'A-000']);
        $this->assignRole($admin, Role::query()->firstOrCreate(['code' => Role::ADMIN], ['name' => '管理者']));

        return $admin;
    }

    /** administration Feature(人事)は持つが integration.manage は持たない利用者。 */
    private function administrationOnlyUser(): User
    {
        $user = User::factory()->create();
        $this->assignRole($user, Role::query()->firstOrCreate(['code' => Role::HR_STAFF], ['name' => '人事担当']));

        return $user;
    }

    private function employee(string $name = '一般 社員', string $employeeNumber = 'E-001'): User
    {
        return User::factory()->create(['name' => $name, 'employee_number' => $employeeNumber]);
    }

    /** 本人の連携を登録し、そのIDを返す。 */
    private function registerFor(User $owner, string $name, string $clientType = IntegrationClientType::API_CLIENT): string
    {
        return $this->actingAs($owner)->postJson('/api/users/me/integrations', [
            'client_type' => $clientType,
            'client_name' => $name,
            'scopes' => [IntegrationScopeType::PROFILE_SELF_READ],
        ])->assertCreated()->json('integration.id');
    }

    /** @return array<int, array<string, mixed>> */
    private function adminList(User $admin, string $query = ''): array
    {
        return $this->actingAs($admin)->getJson('/api/integrations'.$query)->assertOk()->json('data');
    }

    /** @param array<int, array<string, mixed>> $rows */
    private function idsOf(array $rows): array
    {
        return collect($rows)->pluck('id')->all();
    }

    public function test_admin_sees_active_and_disabled_integrations_of_all_employees_with_owner_but_not_revoked(): void
    {
        $admin = $this->admin();
        $a = $this->employee('山田 花子', 'E-100');
        $b = $this->employee('佐藤 次郎', 'E-200');

        $activeA = $this->registerFor($a, 'A有効');
        $disabledA = $this->registerFor($a, 'A無効');
        $this->actingAs($a)->postJson("/api/users/me/integrations/{$disabledA}/disable")->assertOk();
        $activeB = $this->registerFor($b, 'B有効');
        $revokedB = $this->registerFor($b, 'B削除');
        app(CommandBus::class)->dispatch(new RevokeIntegration(
            integrationId: $revokedB,
            revokedByUserId: $b->id,
            reason: IntegrationRevocationReason::USER,
        ));

        $rows = $this->adminList($admin);

        $this->assertEqualsCanonicalizing([$activeA, $disabledA, $activeB], $this->idsOf($rows));
        $this->assertNotContains($revokedB, $this->idsOf($rows));

        $byId = collect($rows)->keyBy('id');
        $this->assertSame('active', $byId[$activeA]['status']);
        $this->assertSame('disabled', $byId[$disabledA]['status']);
        $this->assertSame([
            'id' => $a->id,
            'name' => '山田 花子',
            'employee_number' => 'E-100',
        ], $byId[$activeA]['owner']);
        $this->assertSame($b->id, $byId[$activeB]['owner']['id']);
    }

    public function test_rows_keep_the_integration_resource_fields_and_add_owner(): void
    {
        $admin = $this->admin();
        $owner = $this->employee();
        $id = $this->registerFor($owner, '項目確認');

        $row = $this->adminList($admin)[0];

        $this->assertSame($id, $row['id']);
        $this->assertSame(['id', 'owner_type', 'owner_user_id', 'client_type', 'client_name', 'purpose', 'status', 'revoked_reason', 'last_used_at', 'scopes', 'created_at', 'owner'], array_keys($row));
        $this->assertSame([IntegrationScopeType::PROFILE_SELF_READ], $row['scopes']);
        $this->assertArrayNotHasKey('allows_write_scopes', $row);
    }

    public function test_owner_is_null_when_the_integration_has_no_employee_owner(): void
    {
        $admin = $this->admin();
        $owner = $this->employee();
        $id = $this->registerFor($owner, '所有者なし');
        ApplicationIntegration::query()->whereKey($id)->update(['owner_user_id' => null]);

        $row = collect($this->adminList($admin))->firstWhere('id', $id);

        $this->assertNotNull($row);
        $this->assertNull($row['owner']);
    }

    public function test_q_matches_owner_name_employee_number_and_client_name(): void
    {
        $admin = $this->admin();
        $taro = $this->employee('田中 太郎', 'E-777');
        $other = $this->employee('鈴木 一郎', 'E-888');
        $byName = $this->registerFor($taro, '名前で一致');
        $ownedByOther1 = $this->registerFor($other, '所有者の番号で一致');
        $ownedByOther2 = $this->registerFor($other, 'Claude連携');
        $ownedByOther3 = $this->registerFor($other, '無関係');

        // 氏名の部分一致(所有者)。
        $this->assertEqualsCanonicalizing([$byName], $this->idsOf($this->adminList($admin, '?q=田中')));
        // 社員番号の部分一致(所有者)。同じ所有者の連携は全て出る。
        $this->assertEqualsCanonicalizing([$ownedByOther1, $ownedByOther2, $ownedByOther3], $this->idsOf($this->adminList($admin, '?q=E-888')));
        // 連携名の部分一致。
        $this->assertEqualsCanonicalizing([$ownedByOther2], $this->idsOf($this->adminList($admin, '?q=Claude')));
        // 一致しない。
        $this->assertSame([], $this->adminList($admin, '?q=存在しない'));
    }

    public function test_client_type_and_status_filters(): void
    {
        $admin = $this->admin();
        $owner = $this->employee();
        $api = $this->registerFor($owner, 'API', IntegrationClientType::API_CLIENT);
        $mcp = $this->registerFor($owner, 'MCP', IntegrationClientType::MCP_CLIENT);
        $this->actingAs($owner)->postJson("/api/users/me/integrations/{$mcp}/disable")->assertOk();

        $this->assertEqualsCanonicalizing([$api], $this->idsOf($this->adminList($admin, '?client_type='.IntegrationClientType::API_CLIENT)));
        $this->assertEqualsCanonicalizing([$mcp], $this->idsOf($this->adminList($admin, '?client_type='.IntegrationClientType::MCP_CLIENT)));
        $this->assertEqualsCanonicalizing([$mcp], $this->idsOf($this->adminList($admin, '?status=disabled')));
        $this->assertEqualsCanonicalizing([$api], $this->idsOf($this->adminList($admin, '?status=active')));
        $this->actingAs($admin)->getJson('/api/integrations?status=revoked')->assertUnprocessable();
        $this->actingAs($admin)->getJson('/api/integrations?client_type=unknown')->assertUnprocessable();
    }

    public function test_it_pages_20_rows_like_the_device_list(): void
    {
        $admin = $this->admin();
        $owner = $this->employee();
        for ($i = 1; $i <= 21; $i++) {
            $this->registerFor($owner, "連携{$i}");
        }

        $first = $this->actingAs($admin)->getJson('/api/integrations')->assertOk();
        $this->assertCount(20, $first->json('data'));
        $first->assertJsonPath('meta.total', 21)
            ->assertJsonPath('meta.per_page', 20)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonStructure(['data', 'links', 'meta']);

        $second = $this->actingAs($admin)->getJson('/api/integrations?page=2')->assertOk();
        $this->assertCount(1, $second->json('data'));
    }

    public function test_rows_are_ordered_by_last_used_desc_with_nulls_last_then_created_desc(): void
    {
        $admin = $this->admin();
        $owner = $this->employee();
        $old = $this->registerFor($owner, '古い・未利用');
        $middle = $this->registerFor($owner, '中・未利用');
        $used = $this->registerFor($owner, '利用済み');
        ApplicationIntegration::query()->whereKey($old)->update(['created_at' => now()->subDays(3)]);
        ApplicationIntegration::query()->whereKey($middle)->update(['created_at' => now()->subDays(2)]);
        ApplicationIntegration::query()->whereKey($used)->update(['created_at' => now()->subDays(1)]);
        $usedTokenId = ApplicationIntegration::query()->findOrFail($used)->personal_access_token_id;
        PersonalAccessToken::query()->whereKey($usedTokenId)->update(['last_used_at' => now()->subHour()]);

        // 利用済みが先頭。未利用(null)は最後で、同順は接続日の新しい順(中→古い)。
        $this->assertSame([$used, $middle, $old], $this->idsOf($this->adminList($admin)));
    }

    public function test_employee_without_the_permission_gets_403(): void
    {
        $this->actingAs($this->employee())->getJson('/api/integrations')->assertForbidden();
    }

    public function test_an_administration_user_without_integration_manage_gets_403(): void
    {
        $user = $this->administrationOnlyUser();
        $this->assertTrue(app(EffectiveAccessResolver::class)->hasFeature($user, 'administration'));
        $this->assertFalse(app(EffectiveAccessResolver::class)->hasGlobalPermission($user, 'integration.manage'));

        $this->actingAs($user)->getJson('/api/integrations')->assertForbidden();
    }

    public function test_a_limited_token_of_an_admin_gets_403(): void
    {
        $admin = $this->admin();
        $token = $admin->createToken('limited', [IntegrationScopeType::PROFILE_SELF_READ])->plainTextToken;

        $this->withToken($token)->getJson('/api/integrations')->assertForbidden();
    }

    public function test_the_number_of_queries_does_not_grow_with_the_number_of_rows(): void
    {
        $admin = $this->admin();
        $owner = $this->employee();
        $this->registerFor($owner, '1件目');
        $this->registerFor($owner, '2件目');
        // 初回のactingAsは権限の初期設定(TestCase)を書き込むため、計測の前に1回呼んでおく。
        $this->actingAs($admin)->getJson('/api/integrations')->assertOk();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($admin)->getJson('/api/integrations')->assertOk()->assertJsonPath('meta.total', 2);
        $fewRows = count(DB::getQueryLog());

        for ($i = 0; $i < 3; $i++) {
            $other = $this->employee("社員{$i}", "E-9{$i}");
            $this->registerFor($other, "追加{$i}a");
            $this->registerFor($other, "追加{$i}b");
        }

        DB::flushQueryLog();
        $this->actingAs($admin)->getJson('/api/integrations')->assertOk()->assertJsonPath('meta.total', 8);
        $manyRows = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame($fewRows, $manyRows);
    }

    public function test_the_integration_manage_permission_is_in_the_catalog_and_granted_to_the_admin_role_by_the_seeder(): void
    {
        $this->assertSame(['global'], AccessControlCatalog::PERMISSIONS['integration.manage']['scopes']);
        $this->assertSame('連携管理', AccessControlCatalog::PERMISSIONS['integration.manage']['name']);

        $this->seed([UserManagementSeeder::class, AccessControlSeeder::class]);

        $adminRoleId = DB::table('roles')->where('code', Role::ADMIN)->value('id');
        $adminCodes = DB::table('permission_role')
            ->join('permissions', 'permissions.id', '=', 'permission_role.permission_id')
            ->where('permission_role.role_id', $adminRoleId)
            ->pluck('permissions.code')
            ->all();
        $this->assertContains('integration.manage', $adminCodes);
        $this->assertContains('device.manage', $adminCodes);
    }
}
