<?php

namespace Tests\Feature\UserManagement;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * account.active(EnsureActiveAccount)のテスト。利用できないアカウントは403と機械可読な error_code を返し、
 * 利用できるアカウント(active・leave)は通す。他の403(権限不足など)には error_code を付けない。
 * MCP連携はこの error_code で退職・無効化を判定するため(変更セット 20261223-mcp-revocation-policy)。
 */
class EnsureActiveAccountTest extends TestCase
{
    use RefreshDatabase;

    private const INACTIVE_MESSAGE = 'このアカウントは現在利用できません。';

    public function test_inactive_accounts_are_rejected_with_account_inactive_error_code(): void
    {
        foreach (['pending', 'suspended', 'retired', 'disabled'] as $status) {
            $this->app['auth']->forgetGuards();
            $user = User::factory()->create(['account_status' => $status]);

            $this->actingAs($user)->getJson('/api/access/me')
                ->assertForbidden()
                ->assertExactJson(['message' => self::INACTIVE_MESSAGE, 'error_code' => 'account_inactive']);
        }
    }

    public function test_active_and_leave_accounts_pass_the_middleware(): void
    {
        foreach (['active', 'leave'] as $status) {
            $this->app['auth']->forgetGuards();
            $user = User::factory()->create(['account_status' => $status]);

            $this->actingAs($user)->getJson('/api/access/me')
                ->assertOk()
                ->assertJsonMissingPath('error_code');
        }
    }

    public function test_other_forbidden_responses_do_not_carry_error_code(): void
    {
        // 利用可能なアカウントで権限のない操作を呼ぶ(permission:user.view による403)。
        $user = User::factory()->create(['account_status' => 'active']);
        $target = User::factory()->create(['account_status' => 'active']);

        $response = $this->actingAs($user)->getJson("/api/users/{$target->id}");

        $response->assertForbidden();
        $this->assertArrayNotHasKey('error_code', $response->json() ?? []);
        $this->assertNotSame(self::INACTIVE_MESSAGE, $response->json('message'));
    }
}
