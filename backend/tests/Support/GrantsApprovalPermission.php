<?php

namespace Tests\Support;

use App\Models\Role;
use App\Models\RoleAssignment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * 自己承認・承認者候補のテスト用に、承認の権限(approval.execute)を指定のスコープで付与する/
 * actingAs() が自動で付ける承認タスクスコープの基準割当を外す。
 * 権限の付与はロール割当(RoleAssignment)として行い、ReadModelへは書かない。
 */
trait GrantsApprovalPermission
{
    /** @param 'global'|'approval_task'|'group'|'self' $scopeType */
    protected function grantApprovalPermission(User $user, string $scopeType): void
    {
        DB::table('permissions')->updateOrInsert(
            ['code' => 'approval.execute'],
            ['resource' => 'approval', 'action' => 'execute', 'created_at' => now(), 'updated_at' => now()],
        );
        $permissionId = DB::table('permissions')->where('code', 'approval.execute')->value('id');
        DB::table('permission_scope_types')->insertOrIgnore(['permission_id' => $permissionId, 'scope_type' => $scopeType]);

        $role = Role::query()->create(['code' => 'TEST_APPROVER_'.Str::upper(Str::random(12)), 'name' => 'Approver (test)']);
        $role->update(['status' => 'active']);
        DB::table('permission_role')->insertOrIgnore(['role_id' => $role->id, 'permission_id' => $permissionId]);

        $scopeGroupId = null;
        if ($scopeType === 'group') {
            $groupTypeId = DB::table('group_types')->where('code', 'TEST_APPROVER_GROUP')->value('id')
                ?? DB::table('group_types')->insertGetId(['code' => 'TEST_APPROVER_GROUP', 'name' => 'Test approver group', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
            $scopeGroupId = (string) Str::uuid();
            DB::table('groups')->insert(['id' => $scopeGroupId, 'group_type_id' => $groupTypeId, 'name' => 'Approver group', 'code' => 'TEST_APPROVER_'.Str::upper(Str::random(12)), 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        }

        RoleAssignment::query()->create([
            'subject_type' => 'user',
            'subject_id' => $user->id,
            'role_id' => $role->id,
            'scope_type' => $scopeType,
            'scope_group_id' => $scopeGroupId,
            'includes_descendants' => false,
            'status' => 'active',
            'assigned_by' => $user->id,
        ]);
    }

    /**
     * 承認者として指定する社員を作る。承認権限(承認タスクスコープ)を付けるため、提出時に承認者の権限検査
     * (SubmitWorkflowRequestHandler)を通る。権限の無い承認者が必要なテストは User::factory() で直接作る。
     *
     * @param array<string, mixed> $attributes
     */
    protected function createApprover(array $attributes = []): User
    {
        $approver = User::factory()->create($attributes);
        $this->grantApprovalPermission($approver, 'approval_task');

        return $approver;
    }

    /**
     * actingAs() が付ける承認タスクスコープの基準割当を外す。外した後は、そのユーザーで actingAs() を
     * 呼び直さない(呼ぶと基準割当が再び付く)。認証状態は残るので postJson() 等を直接呼ぶ。
     */
    protected function revokeApprovalBaseline(User $user): void
    {
        DB::table('role_assignments')
            ->where('subject_type', 'user')->where('subject_id', $user->id)
            ->where('scope_type', 'approval_task')->delete();
    }
}
