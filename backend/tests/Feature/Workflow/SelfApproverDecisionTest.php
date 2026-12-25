<?php

namespace Tests\Feature\Workflow;

use App\Domain\Workflow\Aggregates\WorkflowRequestAggregate;
use App\Domain\Workflow\Commands\DraftWorkflowRequest;
use App\Domain\EventSourcing\CommandBus;
use App\Models\User;
use App\Models\WorkflowRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CreatesRequestTypes;
use Tests\Support\GrantsApprovalPermission;
use Tests\TestCase;

/**
 * 申請者本人が承認者に指定された「提出済み」の申請を、本人が承認・差戻し・却下する既存の判定を固定する
 * (変更セット 20261224-mcp-approvals 決定3・受け入れ条件6。自己承認の判定は変えない)。
 *
 * 提出時に自己承認は提出と同時に承認されるため(SelfApprovalPermissionTest)、通常の操作では「提出済み・承認者=申請者」は
 * 作られない。ここでは提出時の権限検査を通さず、提出のイベントを直接記録して、提出後の判定だけを確かめる。
 * 承認の判定(ApproveWorkflowRequestHandler等)は承認者の本人性と状態だけを見ており、承認権限は見ない。
 */
class SelfApproverDecisionTest extends TestCase
{
    use CreatesRequestTypes;
    use GrantsApprovalPermission;
    use RefreshDatabase;

    /**
     * 申請者本人を承認者に指定した提出済みの申請を作る(提出時の判定は通さない)。
     */
    private function submittedToSelf(User $applicant): string
    {
        $this->createRequestTypeIfMissing([
            'code' => 'general_request',
            'name' => '一般申請',
            'form_schema' => [],
            'requires_backoffice_task' => false,
            'is_active' => true,
        ]);

        $id = app(CommandBus::class)->dispatch(new DraftWorkflowRequest(
            requestTypeCode: 'general_request',
            applicantUserId: $applicant->id,
            title: '自己承認の申請',
            formData: [],
            approverUserId: $applicant->id,
        ))->id;

        WorkflowRequestAggregate::retrieve($id)
            ->submit(approverUserId: $applicant->id, submittedByUserId: $applicant->id)
            ->persist();

        $this->assertSame('submitted', WorkflowRequest::query()->findOrFail($id)->status);

        return $id;
    }

    /** 承認者本人の限定トークン(連携)で呼ぶ。 */
    private function asToken(User $user, array $abilities): static
    {
        $plain = $user->createToken('test', $abilities)->plainTextToken;
        $this->app['auth']->forgetGuards();

        return $this->withToken($plain);
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function decisions(): array
    {
        $cases = [];
        foreach (['approve' => 'approved', 'return' => 'returned', 'reject' => 'rejected'] as $operation => $resulting) {
            $cases["連携 / {$operation}"] = ['token', $operation, $resulting];
            $cases["画面 / {$operation}"] = ['session', $operation, $resulting];
        }

        return $cases;
    }

    #[DataProvider('decisions')]
    public function test_the_applicant_who_is_the_designated_approver_can_decide_the_submitted_request(string $route, string $operation, string $resulting): void
    {
        $applicant = User::factory()->create();
        $this->grantApprovalPermission($applicant, 'approval_task');
        $id = $this->submittedToSelf($applicant);

        $body = match ($operation) {
            'return' => ['comment' => '本人が差戻し'],
            'reject' => ['reason' => '本人が却下'],
            default => [],
        };

        $response = $route === 'token'
            ? $this->asToken($applicant, ['approvals:self:decide'])->postJson("/api/workflow-requests/{$id}/{$operation}", $body)
            : $this->actingAs($applicant)->postJson("/api/workflow-requests/{$id}/{$operation}", $body);

        // 既存の判定: 承認者本人(=申請者本人)で提出済みなら、経路によらず決裁できる。
        $response->assertOk()->assertJsonPath('status', $resulting);
        $this->assertSame($resulting, WorkflowRequest::query()->findOrFail($id)->status);
    }

    public function test_without_the_approval_permission_the_designated_applicant_cannot_decide_even_with_the_decide_token(): void
    {
        // 承認権限を持たない申請者は、承認者に指定されていても承認ルートの権限検査で403になり、状態は変わらない。
        $applicant = User::factory()->create();
        $id = $this->submittedToSelf($applicant);

        $this->asToken($applicant, ['approvals:self:decide'])->postJson("/api/workflow-requests/{$id}/approve")
            ->assertForbidden();
        $this->assertSame('submitted', WorkflowRequest::query()->findOrFail($id)->status);
    }
}
