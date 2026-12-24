<?php

namespace Tests\Feature\Workflow;

use App\Models\User;
use App\Models\WorkflowRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;
use Tests\Support\CreatesRequestTypes;
use Tests\Support\GrantsApprovalPermission;
use Tests\TestCase;

/**
 * 連携の限定トークン(ability)で、承認系(閲覧・決裁)と申請詳細の閲覧が、スコープに応じて制限されることを確かめる
 * (変更セット 20261224-mcp-approvals 決定3。docs/25 UC-I002)。フルアクセス(Web)の動作は従来どおり。
 */
class ApprovalAbilityTest extends TestCase
{
    use CreatesRequestTypes;
    use GrantsApprovalPermission;
    use RefreshDatabase;

    /** 限定トークン(Bearer)でAPIを呼ぶためのテストクライアント。 */
    private function asToken(User $user, array $abilities): static
    {
        $plain = $user->createToken('test', $abilities)->plainTextToken;
        $this->app['auth']->forgetGuards();

        return $this->withToken($plain);
    }

    /** 申請者が申請を提出し、承認者を指定した申請のIDを返す(承認者は承認権限を持つ)。 */
    private function submittedRequestFor(User $applicant, User $approver): string
    {
        $this->createRequestTypeIfMissing([
            'code' => 'business_card',
            'name' => '名刺申請',
            'form_schema' => [['key' => 'amount', 'label' => '金額', 'type' => 'number', 'required' => true]],
            'requires_backoffice_task' => false,
            'is_active' => true,
        ]);

        $id = $this->actingAs($applicant)->postJson('/api/workflow-requests', [
            'request_type_code' => 'business_card',
            'title' => '名刺',
            'form_data' => ['amount' => 1000],
            'approver_user_id' => $approver->id,
        ])->assertCreated()->json('id');

        $this->actingAs($applicant)->postJson("/api/workflow-requests/{$id}/submit")->assertOk();
        $this->app['auth']->forgetGuards();

        return $id;
    }

    public function test_to_approve_list_needs_the_approvals_read_ability(): void
    {
        $approver = $this->createApprover();

        $this->asToken($approver, ['approvals:self:read'])->getJson('/api/workflow-requests/to-approve')->assertOk();
        $this->asToken($approver, ['approvals:self:decide'])->getJson('/api/workflow-requests/to-approve')->assertForbidden();
        $this->asToken($approver, ['profile:self:read'])->getJson('/api/workflow-requests/to-approve')->assertForbidden();
    }

    public function test_approve_return_and_reject_need_the_approvals_decide_ability(): void
    {
        $applicant = User::factory()->create();
        $approver = $this->createApprover();

        $id = $this->submittedRequestFor($applicant, $approver);
        $this->asToken($approver, ['approvals:self:read'])->postJson("/api/workflow-requests/{$id}/approve")->assertForbidden();
        $this->asToken($approver, ['approvals:self:read'])->postJson("/api/workflow-requests/{$id}/return", ['comment' => '差戻し'])->assertForbidden();
        $this->asToken($approver, ['approvals:self:read'])->postJson("/api/workflow-requests/{$id}/reject", ['reason' => '却下'])->assertForbidden();
        $this->assertSame('submitted', $this->statusOf($id));

        $this->asToken($approver, ['approvals:self:decide'])->postJson("/api/workflow-requests/{$id}/approve")->assertOk()->assertJsonPath('status', 'approved');
        $this->assertSame('approved', $this->statusOf($id));
    }

    public function test_returning_with_the_decide_ability_returns_the_request(): void
    {
        $applicant = User::factory()->create();
        $approver = $this->createApprover();
        $id = $this->submittedRequestFor($applicant, $approver);

        $this->asToken($approver, ['approvals:self:decide'])->postJson("/api/workflow-requests/{$id}/return", ['comment' => '金額を確認'])
            ->assertOk()->assertJsonPath('status', 'returned');
    }

    public function test_show_for_a_limited_token_is_allowed_only_for_the_applicant_and_the_approver(): void
    {
        $applicant = User::factory()->create();
        $approver = $this->createApprover();
        $stranger = User::factory()->create();
        $id = $this->submittedRequestFor($applicant, $approver);

        $this->asToken($applicant, ['approvals:self:read'])->getJson("/api/workflow-requests/{$id}")->assertOk();
        $this->asToken($approver, ['approvals:self:read'])->getJson("/api/workflow-requests/{$id}")->assertOk();
        $this->asToken($stranger, ['approvals:self:read'])->getJson("/api/workflow-requests/{$id}")->assertForbidden();
        $this->asToken($stranger, ['profile:self:read'])->getJson("/api/workflow-requests/{$id}")->assertForbidden();
    }

    public function test_show_for_the_web_session_still_returns_any_request_without_a_subject(): void
    {
        $applicant = User::factory()->create();
        $approver = $this->createApprover();
        $stranger = User::factory()->create();
        $id = $this->submittedRequestFor($applicant, $approver);

        $this->actingAs($stranger)->getJson("/api/workflow-requests/{$id}")->assertOk();
    }

    /**
     * 承認系・休暇の書き込み系のルートに ability が付いていること(限定トークンのデフォルト拒否の明示的なオプトイン)。
     * 対象外のルート(一括承認・履歴)には付けないことも確かめる。
     */
    public function test_the_ability_middleware_is_declared_on_the_approval_and_leave_routes(): void
    {
        $expected = [
            ['GET', 'api/workflow-requests/to-approve', 'approvals:self:read'],
            ['GET', 'api/workflow-requests/{workflowRequest}', 'approvals:self:read'],
            ['POST', 'api/workflow-requests/{workflowRequest}/approve', 'approvals:self:decide'],
            ['POST', 'api/workflow-requests/{workflowRequest}/return', 'approvals:self:decide'],
            ['POST', 'api/workflow-requests/{workflowRequest}/reject', 'approvals:self:decide'],
            ['POST', 'api/paid-leave/requests/{paidLeaveRequest}/cancel', 'leave:self:create'],
            ['POST', 'api/special-leave/requests', 'leave:self:create'],
            ['POST', 'api/special-leave/requests/workflow', 'leave:self:create'],
            ['POST', 'api/special-leave/requests/{specialLeaveRequest}/cancel', 'leave:self:create'],
            ['POST', 'api/compensatory-leave/requests', 'leave:self:create'],
            ['POST', 'api/compensatory-leave/requests/workflow', 'leave:self:create'],
            ['POST', 'api/compensatory-leave/requests/{compensatoryLeaveRequest}/cancel', 'leave:self:create'],
            ['POST', 'api/shift-swap/requests', 'leave:self:create'],
            ['POST', 'api/shift-swap/requests/workflow', 'leave:self:create'],
            ['POST', 'api/shift-swap/requests/{shiftSwapRequest}/cancel', 'leave:self:create'],
        ];

        foreach ($expected as [$method, $uri, $ability]) {
            $this->assertContains("ability:{$ability}", $this->middlewareOf($method, $uri), "{$method} {$uri}");
        }

        // 対象外: 一括承認・履歴・申請の作成などはability未付与のまま(触らない)。
        $this->assertNoAbilityMiddleware('POST', 'api/workflow-requests/bulk-approve');
        $this->assertNoAbilityMiddleware('GET', 'api/workflow-requests/{workflowRequest}/history');
    }

    /** @return list<string> */
    private function middlewareOf(string $method, string $uri): array
    {
        return $this->routeFor($method, $uri)->gatherMiddleware();
    }

    private function assertNoAbilityMiddleware(string $method, string $uri): void
    {
        $abilities = array_filter(
            $this->routeFor($method, $uri)->gatherMiddleware(),
            fn (string $middleware) => str_starts_with($middleware, 'ability:'),
        );
        $this->assertSame([], array_values($abilities), $uri);
    }

    private function routeFor(string $method, string $uri): Route
    {
        $route = collect(RouteFacade::getRoutes()->getRoutes())->first(
            fn (Route $route) => $route->uri() === $uri && in_array($method, $route->methods(), true),
        );
        $this->assertNotNull($route, "{$method} {$uri} のルートが無い");

        return $route;
    }

    private function statusOf(string $id): string
    {
        return WorkflowRequest::query()->findOrFail($id)->status;
    }
}
