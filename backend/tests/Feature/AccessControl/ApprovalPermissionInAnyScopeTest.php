<?php

namespace Tests\Feature\AccessControl;

use App\Domain\AccessControl\Services\EffectiveAccessResolver;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\GrantsApprovalPermission;
use Tests\TestCase;

/**
 * 承認の権限(自己承認・承認者候補)の判定が、承認ルートの判定(EnsureEffectivePermissionの
 * resourceモード = hasPermission をリソース指定なしで呼ぶ)と同じ結果になることを確かめる。
 */
class ApprovalPermissionInAnyScopeTest extends TestCase
{
    use GrantsApprovalPermission;
    use RefreshDatabase;

    public function test_the_in_any_scope_judgement_matches_the_approval_route_for_every_scope(): void
    {
        $resolver = app(EffectiveAccessResolver::class);
        $users = ['none' => User::factory()->create()];
        foreach (['global', 'approval_task', 'group', 'self'] as $scope) {
            $users[$scope] = User::factory()->create();
            $this->grantApprovalPermission($users[$scope], $scope);
        }

        $expected = ['none' => false, 'global' => true, 'approval_task' => true, 'group' => false, 'self' => false];
        foreach ($users as $label => $user) {
            $this->assertSame($expected[$label], $resolver->hasPermissionInAnyScope($user, 'approval.execute'), $label);
            $this->assertSame(
                $resolver->hasPermission($user, 'approval.execute'),
                $resolver->hasPermissionInAnyScope($user, 'approval.execute'),
                "{$label}: 承認ルートの判定と一致する",
            );
        }

        $ids = $resolver->userIdsWithPermissionInAnyScope('approval.execute');
        $this->assertEqualsCanonicalizing([$users['global']->id, $users['approval_task']->id], $ids->all());
        // 既存の global のみの一覧は変わらない。
        $this->assertSame([$users['global']->id], $resolver->userIdsWithGlobalPermission('approval.execute')->all());
    }

    public function test_an_expired_assignment_is_not_a_permission(): void
    {
        $resolver = app(EffectiveAccessResolver::class);
        $user = User::factory()->create();
        $this->grantApprovalPermission($user, 'global');
        DB::table('role_assignments')->where('subject_id', $user->id)->update(['ends_at' => now()->subDay()]);

        $this->assertFalse($resolver->hasPermissionInAnyScope($user, 'approval.execute'));
        $this->assertSame([], $resolver->userIdsWithPermissionInAnyScope('approval.execute')->all());
    }
}
