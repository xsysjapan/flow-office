<?php

namespace Tests\Feature\UserManagement;

use App\Http\Resources\UserSearchResource;
use App\Models\ExternalIdentity;
use App\Models\IntegrationScopeType;
use App\Models\Role;
use App\Models\RoleAssignment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\GrantsApprovalPermission;
use Tests\TestCase;

/**
 * GET /users・GET /users/{user} は入社日・退社日・雇用区分・ロールを含むため
 * role:admin,hr_staff限定。承認者選択(UserPicker)等、一般社員も使う軽量な検索は
 * GET /users/search を使う(機微な項目を返さない)。
 */
class UserSearchAndAccessTest extends TestCase
{
    use GrantsApprovalPermission;
    use RefreshDatabase;

    public function test_a_plain_employee_cannot_list_users_via_the_admin_index(): void
    {
        $employee = User::factory()->create();

        $this->actingAs($employee)->getJson('/api/users')->assertForbidden();
    }

    public function test_a_plain_employee_cannot_view_another_users_detail(): void
    {
        $employee = User::factory()->create();
        $other = User::factory()->create();

        $this->actingAs($employee)->getJson("/api/users/{$other->id}")->assertForbidden();
    }

    public function test_admin_can_list_and_view_users(): void
    {
        $admin = User::factory()->create();
        $this->assignRole($admin, Role::query()->create(['code' => Role::ADMIN, 'name' => '管理者']));
        $other = User::factory()->create();

        $this->actingAs($admin)->getJson('/api/users')->assertOk();
        $this->actingAs($admin)->getJson("/api/users/{$other->id}")->assertOk();
    }

    public function test_a_plain_employee_can_search_users_but_only_gets_picker_safe_fields(): void
    {
        $employee = User::factory()->create();
        $other = User::factory()->create(['name' => '検索対象太郎']);
        DB::table('features')->insert([
            'code' => 'administration',
            'name' => '管理',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->actingAs($employee)->getJson('/api/users/search?q=検索対象');

        $response->assertOk();
        $response->assertJsonPath('data.0.id', $other->id);
        $response->assertJsonPath('data.0.name', $other->name);
        $response->assertJsonMissingPath('data.0.hire_date');
        $response->assertJsonMissingPath('data.0.termination_date');
        $response->assertJsonMissingPath('data.0.employment_status');
        $response->assertJsonMissingPath('data.0.roles');
    }

    /**
     * 備品貸出申請の承認者選択(asset.manage絞り込み)等、`?permission=`で
     * globalスコープの権限保有者だけに絞り込めること。
     */
    public function test_search_can_be_filtered_to_users_holding_a_global_permission(): void
    {
        $employee = User::factory()->create();
        $manager = User::factory()->create(['name' => '備品担当太郎']);
        $nonManager = User::factory()->create(['name' => '備品担当外花子']);
        $this->grantGlobalPermission($manager, 'asset.manage');

        $response = $this->actingAs($employee)->getJson('/api/users/search?permission=asset.manage');

        $response->assertOk();
        $ids = collect($response->json('data'))->pluck('id');
        $this->assertTrue($ids->contains($manager->id));
        $this->assertFalse($ids->contains($nonManager->id));
    }

    /**
     * 承認者の候補(承認ルートと同じ範囲)。matches_any_scope=1 で global・approval_task の権限者だけを返す。
     */
    public function test_search_with_matches_any_scope_returns_global_and_approval_task_holders_only(): void
    {
        $viewer = User::factory()->create();
        $global = User::factory()->create(['name' => '承認全体']);
        $task = User::factory()->create(['name' => '承認タスク']);
        $group = User::factory()->create(['name' => '承認グループのみ']);
        $none = User::factory()->create(['name' => '権限なし']);
        $this->grantApprovalPermission($global, 'global');
        $this->grantApprovalPermission($task, 'approval_task');
        $this->grantApprovalPermission($group, 'group');

        $this->actingAs($viewer);
        $this->revokeApprovalBaseline($viewer);

        $ids = fn (string $query) => collect($this->getJson("/api/users/search?{$query}")->assertOk()->json('data'))->pluck('id');

        $any = $ids('permission=approval.execute&matches_any_scope=1');
        $this->assertEqualsCanonicalizing([$global->id, $task->id], $any->all());
        // 指定なし・0は従来どおり global のみ。
        $this->assertSame([$global->id], $ids('permission=approval.execute')->all());
        $this->assertSame([$global->id], $ids('permission=approval.execute&matches_any_scope=0')->all());
        $this->assertFalse($ids('permission=approval.execute&matches_any_scope=1')->contains($none->id));
        $this->getJson('/api/users/search?permission=approval.execute&matches_any_scope=true')->assertStatus(422);
    }

    public function test_search_without_permission_returns_all_matching_users(): void
    {
        $employee = User::factory()->create();
        $someone = User::factory()->create(['name' => '任意の社員']);

        $response = $this->actingAs($employee)->getJson('/api/users/search?q=任意の社員');

        $response->assertOk();
        $response->assertJsonPath('data.0.id', $someone->id);
    }

    public function test_search_by_ids_returns_only_the_specified_users(): void
    {
        $employee = User::factory()->create();
        $first = User::factory()->create(['name' => 'ID指定一郎']);
        $second = User::factory()->create(['name' => 'ID指定二郎']);
        $third = User::factory()->create(['name' => 'ID指定三郎']);

        $response = $this->actingAs($employee)->getJson('/api/users/search?'.http_build_query([
            'ids' => [$first->id, $second->id],
        ]));

        $response->assertOk();
        $ids = collect($response->json('data'))->pluck('id');
        $this->assertCount(2, $ids);
        $this->assertTrue($ids->contains($first->id));
        $this->assertTrue($ids->contains($second->id));
        $this->assertFalse($ids->contains($third->id));
    }

    public function test_search_by_ids_ignores_well_formed_uuids_that_do_not_exist(): void
    {
        $employee = User::factory()->create();
        $existing = User::factory()->create(['name' => 'ID存在確認太郎']);
        $missing = (string) Str::uuid();

        $response = $this->actingAs($employee)->getJson('/api/users/search?'.http_build_query([
            'ids' => [$missing, $existing->id],
        ]));

        $response->assertOk();
        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.id', $existing->id);
    }

    public function test_search_by_ids_rejects_malformed_uuid_with_422(): void
    {
        $employee = User::factory()->create();
        $existing = User::factory()->create();

        $response = $this->actingAs($employee)->getJson('/api/users/search?'.http_build_query([
            'ids' => [$existing->id, 'not-a-uuid'],
        ]));

        $response->assertStatus(422);
    }

    public function test_search_by_ids_rejects_more_than_100_ids_with_422(): void
    {
        $employee = User::factory()->create();
        $ids = [];
        for ($i = 0; $i < 101; $i++) {
            $ids[] = (string) Str::uuid();
        }

        $response = $this->actingAs($employee)->getJson('/api/users/search?'.http_build_query(['ids' => $ids]));

        $response->assertStatus(422);
    }

    public function test_a_plain_employee_can_search_by_ids(): void
    {
        $employee = User::factory()->create();
        $target = User::factory()->create(['name' => 'ID検索対象花子']);

        $response = $this->actingAs($employee)->getJson('/api/users/search?'.http_build_query([
            'ids' => [$target->id],
        ]));

        $response->assertOk();
        $response->assertJsonPath('data.0.id', $target->id);
        $response->assertJsonPath('data.0.name', $target->name);
    }

    public function test_search_by_ids_defaults_per_page_to_the_number_of_ids(): void
    {
        $employee = User::factory()->create();
        $users = User::factory()->count(60)->create();
        $ids = $users->pluck('id')->all();

        $response = $this->actingAs($employee)->getJson('/api/users/search?'.http_build_query(['ids' => $ids]));

        $response->assertOk();
        $response->assertJsonCount(60, 'data');
        $response->assertJsonPath('meta.per_page', 60);
        $response->assertJsonPath('meta.total', 60);
    }

    /**
     * grantSelfPermission()はself scopeでEmployee共有ロールへ付与するため、globalスコープの
     * 絞り込みテストには使えない。専用RoleでglobalスコープのRoleAssignmentを作る。
     */
    private function grantGlobalPermission(User $user, string $code): void
    {
        [$resource, $action] = explode('.', $code, 2);
        DB::table('permissions')->updateOrInsert(
            ['code' => $code],
            ['resource' => $resource, 'action' => $action, 'created_at' => now(), 'updated_at' => now()],
        );
        $permissionId = DB::table('permissions')->where('code', $code)->value('id');
        DB::table('permission_scope_types')->insertOrIgnore(['permission_id' => $permissionId, 'scope_type' => 'global']);

        $role = Role::query()->create(['code' => 'GLOBAL_PERM_'.Str::upper(Str::random(12)), 'name' => 'Global permission (test)']);
        DB::table('permission_role')->insertOrIgnore(['role_id' => $role->id, 'permission_id' => $permissionId]);

        RoleAssignment::query()->create([
            'subject_type' => 'user',
            'subject_id' => $user->id,
            'role_id' => $role->id,
            'scope_type' => 'global',
            'scope_group_id' => null,
            'includes_descendants' => false,
            'status' => 'active',
            'assigned_by' => $user->id,
        ]);
    }

    public function test_index_external_filters_accept_only_1_or_0(): void
    {
        $admin = User::factory()->create(['name' => '管理者']);
        $this->assignRole($admin, Role::query()->create(['code' => Role::ADMIN, 'name' => '管理者']));
        $linked = User::factory()->create(['name' => 'Microsoft連携済み']);
        $hr = User::factory()->create(['name' => '外部HR管理']);
        $none = User::factory()->create(['name' => '未連携']);
        foreach ([[$linked, 'MICROSOFT_ENTRA'], [$hr, 'EXTERNAL_HR']] as [$user, $provider]) {
            ExternalIdentity::query()->create(['user_id' => $user->id, 'provider' => $provider, 'external_subject_id' => 'sub-'.$user->id, 'status' => 'active']);
        }

        $ids = fn ($query) => array_column($this->actingAs($admin)->getJson('/api/users'.$query)->assertOk()->json('data'), 'id');

        $unlinked = $ids('?external_unlinked=1');
        $this->assertNotContains($linked->id, $unlinked);
        $this->assertContains($none->id, $unlinked);
        $this->assertContains($hr->id, $unlinked);

        $this->assertSame([$hr->id], $ids('?external_hr=1'));

        foreach (['?external_unlinked=0', '?external_hr=0', ''] as $query) {
            $all = $ids($query);
            $this->assertContains($linked->id, $all);
            $this->assertContains($none->id, $all);
        }

        foreach (['external_unlinked', 'external_hr'] as $param) {
            $this->actingAs($admin)->getJson("/api/users?{$param}=true")->assertStatus(422)->assertJsonValidationErrors($param);
        }
    }

    /**
     * `ability:approver:search`を付けても、フルアクセス(`*`)のトークンは従来どおり検索できる(SPAへの影響なし)。
     */
    public function test_full_access_token_can_still_search_users_after_adding_the_approver_search_ability(): void
    {
        $employee = User::factory()->create();
        $other = User::factory()->create(['name' => 'フルアクセス検索対象']);
        Sanctum::actingAs($employee, ['*']);

        $this->getJson('/api/users/search?q=フルアクセス検索対象')
            ->assertOk()
            ->assertJsonPath('data.0.id', $other->id);
    }

    /**
     * 承認者候補の検索スコープ(approver:search)だけを持つ限定トークン(AI連携)は検索できる。
     */
    public function test_limited_token_with_approver_search_scope_can_search_users(): void
    {
        $employee = User::factory()->create();
        $other = User::factory()->create(['name' => '限定トークン検索対象']);
        // 限定トークンの検索は承認者候補(approval.execute)に固定されるため、対象は承認権限者にする。
        $this->grantApprovalPermission($other, 'global');
        Sanctum::actingAs($employee, [IntegrationScopeType::APPROVER_SEARCH]);

        $this->getJson('/api/users/search?q=限定トークン検索対象')
            ->assertOk()
            ->assertJsonPath('data.0.id', $other->id);
    }

    /**
     * approver:searchを持たない限定トークン(他の連携スコープだけ)は403。
     */
    public function test_limited_token_without_approver_search_scope_is_forbidden_from_user_search(): void
    {
        $employee = User::factory()->create();
        Sanctum::actingAs($employee, [
            IntegrationScopeType::PROFILE_SELF_READ,
            IntegrationScopeType::ATTENDANCE_SELF_READ,
        ]);

        $this->getJson('/api/users/search?q=誰か')->assertForbidden();
    }

    /** 部署・役職でも検索できる(全呼び出し元に適用。フルアクセスのトークン)。 */
    public function test_search_matches_department_and_job_title_for_full_access(): void
    {
        $employee = User::factory()->create();
        $byDepartment = User::factory()->create(['name' => '部署検索太郎', 'department' => '検索部署営業部']);
        $byJobTitle = User::factory()->create(['name' => '役職検索次郎', 'job_title' => '検索役職課長']);
        $unrelated = User::factory()->create(['name' => '無関係三郎', 'department' => '別の部署']);

        $department = collect($this->actingAs($employee)->getJson('/api/users/search?q=検索部署営業')->assertOk()->json('data'))->pluck('id');
        $this->assertSame([$byDepartment->id], $department->all());

        $jobTitle = collect($this->actingAs($employee)->getJson('/api/users/search?q=検索役職課長')->assertOk()->json('data'))->pluck('id');
        $this->assertSame([$byJobTitle->id], $jobTitle->all());

        $this->assertFalse($department->contains($unrelated->id));
    }

    /** 部署・役職でのヒットは限定トークンでも有効(承認者候補に限る)。応答にemailのキーを含めない。 */
    public function test_limited_token_matches_department_and_job_title_and_omits_the_email_key(): void
    {
        $employee = User::factory()->create();
        $target = User::factory()->create([
            'name' => '限定部署太郎',
            'email' => 'limited-dept@example.test',
            'department' => '限定検索営業部',
            'job_title' => '限定検索課長',
        ]);
        $this->grantApprovalPermission($target, 'global');
        Sanctum::actingAs($employee, [IntegrationScopeType::APPROVER_SEARCH]);

        $byDepartment = $this->getJson('/api/users/search?q=限定検索営業')->assertOk();
        $byDepartment->assertJsonCount(1, 'data');
        $byDepartment->assertJsonPath('data.0.id', $target->id);
        $byDepartment->assertJsonPath('data.0.department', '限定検索営業部');
        $this->assertArrayNotHasKey('email', $byDepartment->json('data.0'));

        $byJobTitle = $this->getJson('/api/users/search?q=限定検索課長')->assertOk();
        $byJobTitle->assertJsonPath('data.0.id', $target->id);
        $this->assertArrayNotHasKey('email', $byJobTitle->json('data.0'));
        $this->assertSame(['department', 'id', 'job_title', 'name'], collect(array_keys($byJobTitle->json('data.0')))->sort()->values()->all());
    }

    /** 限定トークンでは q をメールアドレスの一致に使えない(メールだけに一致する検索は0件)。 */
    public function test_limited_token_query_that_matches_only_the_email_returns_nothing(): void
    {
        $employee = User::factory()->create();
        $target = User::factory()->create(['name' => '限定メール一致', 'email' => 'limited-mail-only@example.test']);
        $this->grantApprovalPermission($target, 'global');
        Sanctum::actingAs($employee, [IntegrationScopeType::APPROVER_SEARCH]);

        $this->getJson('/api/users/search?q=limited-mail-only')->assertOk()->assertJsonCount(0, 'data');
        // 同じ社員は氏名では見つかる(メールの一致だけが除外される)。
        $this->getJson('/api/users/search?q=限定メール一致')->assertOk()->assertJsonPath('data.0.id', $target->id);
    }

    /**
     * 限定トークンは permission・matches_any_scope・ids を指定しても承認者候補(approval.execute・承認ルートの範囲)に固定され、
     * 承認権限のない社員は返らない。ids指定では絞られない(ids指定の外の承認権限者も返る)。
     */
    public function test_limited_token_is_fixed_to_approver_candidates_and_ignores_permission_and_ids(): void
    {
        $employee = User::factory()->create();
        $globalHolder = User::factory()->create(['name' => '固定承認全体']);
        $taskHolder = User::factory()->create(['name' => '固定承認タスク']);
        $nonHolder = User::factory()->create(['name' => '固定非権限者']);
        $this->grantApprovalPermission($globalHolder, 'global');
        $this->grantApprovalPermission($taskHolder, 'approval_task');
        Sanctum::actingAs($employee, [IntegrationScopeType::APPROVER_SEARCH]);

        // permission=asset.manage・matches_any_scope=0・ids=[非権限者] を指定しても、承認権限者(範囲はどちらも)が返る。
        $response = $this->getJson('/api/users/search?'.http_build_query([
            'permission' => 'asset.manage',
            'matches_any_scope' => 0,
            'ids' => [$nonHolder->id],
        ]))->assertOk();

        $ids = collect($response->json('data'))->pluck('id');
        $this->assertTrue($ids->contains($globalHolder->id));
        $this->assertTrue($ids->contains($taskHolder->id));
        $this->assertFalse($ids->contains($nonHolder->id));
    }

    /** 限定トークンの判定。`*`能力・トークン無し(セッション・actingAs)はフル扱い、限定能力のトークンだけ限定。 */
    public function test_only_a_token_without_the_full_ability_is_treated_as_limited(): void
    {
        $user = User::factory()->create();

        $session = Request::create('/api/users/search');
        $session->setUserResolver(fn () => $user);
        $this->assertFalse(UserSearchResource::isLimitedApproverSearch($session));

        Sanctum::actingAs($user, ['*']);
        $full = Request::create('/api/users/search');
        $full->setUserResolver(fn () => $user);
        $this->assertFalse(UserSearchResource::isLimitedApproverSearch($full));

        Sanctum::actingAs($user, [IntegrationScopeType::APPROVER_SEARCH]);
        $limited = Request::create('/api/users/search');
        $limited->setUserResolver(fn () => $user);
        $this->assertTrue(UserSearchResource::isLimitedApproverSearch($limited));
    }

    /** フルアクセスのトークンは限定されず、メールでも一致し、応答にもメールを含む(Webの挙動は変えない)。 */
    public function test_full_access_token_matches_email_and_returns_it(): void
    {
        $employee = User::factory()->create();
        $target = User::factory()->create(['name' => 'フル メール', 'email' => 'full-mail-match@example.test']);
        Sanctum::actingAs($employee, ['*']);

        $response = $this->getJson('/api/users/search?q=full-mail-match')->assertOk();
        $response->assertJsonPath('data.0.id', $target->id);
        $response->assertJsonPath('data.0.email', 'full-mail-match@example.test');
    }
}
