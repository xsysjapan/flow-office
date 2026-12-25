<?php

namespace Tests\Feature\Workflow;

use App\Models\User;
use App\Models\WorkflowRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CreatesRequestTypes;
use Tests\Support\GrantsApprovalPermission;
use Tests\TestCase;

/**
 * 提出済み以外の申請に対する承認・差戻し・却下は422で拒否され、状態が変わらないことを確かめる
 * (変更セット 20261224-mcp-approvals 受け入れ条件4。連携(decide)経由と画面経由の両方)。
 */
class DecisionOnNonSubmittedRequestTest extends TestCase
{
    use CreatesRequestTypes;
    use GrantsApprovalPermission;
    use RefreshDatabase;

    private User $applicant;

    private User $approver;

    protected function setUp(): void
    {
        parent::setUp();

        $this->applicant = User::factory()->create();
        $this->approver = $this->createApprover();
        $this->createRequestType([
            'code' => 'general_request',
            'name' => '一般申請',
            'form_schema' => [],
            'requires_backoffice_task' => false,
            'is_active' => true,
        ]);
    }

    /** 承認者を指定した申請を作り、指定の状態にする(状態は通常の操作で作る)。 */
    private function requestIn(string $state): string
    {
        $id = $this->actingAs($this->applicant)->postJson('/api/workflow-requests', [
            'request_type_code' => 'general_request',
            'title' => '状態違いの申請',
            'form_data' => [],
            'approver_user_id' => $this->approver->id,
        ])->assertCreated()->json('id');

        if ($state === 'draft') {
            return $id;
        }

        if ($state === 'cancelled') {
            $this->actingAs($this->applicant)->postJson("/api/workflow-requests/{$id}/cancel", ['reason' => 'やめる'])->assertOk();

            return $id;
        }

        $this->actingAs($this->applicant)->postJson("/api/workflow-requests/{$id}/submit")->assertOk();

        match ($state) {
            'submitted' => null,
            'approved' => $this->actingAs($this->approver)->postJson("/api/workflow-requests/{$id}/approve")->assertOk(),
            'returned' => $this->actingAs($this->approver)->postJson("/api/workflow-requests/{$id}/return", ['comment' => '差戻し'])->assertOk(),
            'rejected' => $this->actingAs($this->approver)->postJson("/api/workflow-requests/{$id}/reject", ['reason' => '却下'])->assertOk(),
        };
        $this->app['auth']->forgetGuards();

        return $id;
    }

    /** 承認者本人の限定トークン(連携)で呼ぶ。 */
    private function asToken(User $user, array $abilities): static
    {
        $plain = $user->createToken('test', $abilities)->plainTextToken;
        $this->app['auth']->forgetGuards();

        return $this->withToken($plain);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function nonSubmittedDecisions(): array
    {
        $cases = [];
        foreach (['approved', 'returned', 'rejected', 'cancelled'] as $state) {
            foreach (['approve', 'return', 'reject'] as $operation) {
                $cases["{$state} / {$operation}"] = [$state, $operation];
            }
        }

        return $cases;
    }

    /** @return array<string, mixed> */
    private function bodyFor(string $operation): array
    {
        return match ($operation) {
            'return' => ['comment' => '差戻し'],
            'reject' => ['reason' => '却下'],
            default => [],
        };
    }

    /** 提出済み以外の状態は、承認・差戻し・却下のいずれも422(draft/submitted以外の状態違い)。 */
    #[DataProvider('nonSubmittedDecisions')]
    public function test_a_decision_on_a_non_submitted_request_is_422_through_the_linked_token(string $state, string $operation): void
    {
        $id = $this->requestIn($state);
        $before = WorkflowRequest::query()->findOrFail($id)->status;

        $this->asToken($this->approver, ['approvals:self:decide'])
            ->postJson("/api/workflow-requests/{$id}/{$operation}", $this->bodyFor($operation))
            ->assertUnprocessable()
            ->assertJsonStructure(['message']);

        $this->assertSame($before, WorkflowRequest::query()->findOrFail($id)->status);
    }

    #[DataProvider('nonSubmittedDecisions')]
    public function test_a_decision_on_a_non_submitted_request_is_422_on_the_web_screen(string $state, string $operation): void
    {
        $id = $this->requestIn($state);
        $before = WorkflowRequest::query()->findOrFail($id)->status;

        $this->actingAs($this->approver)
            ->postJson("/api/workflow-requests/{$id}/{$operation}", $this->bodyFor($operation))
            ->assertUnprocessable()
            ->assertJsonStructure(['message']);

        $this->assertSame($before, WorkflowRequest::query()->findOrFail($id)->status);
    }

    public function test_the_refusal_message_says_only_a_submitted_request_can_be_decided(): void
    {
        $id = $this->requestIn('approved');

        $this->actingAs($this->approver)->postJson("/api/workflow-requests/{$id}/approve")
            ->assertJsonPath('message', '提出済みの申請のみ承認できます。');
        $this->app['auth']->forgetGuards();

        $returned = $this->requestIn('returned');
        $this->actingAs($this->approver)->postJson("/api/workflow-requests/{$returned}/return", ['comment' => 'x'])
            ->assertJsonPath('message', '提出済みの申請のみ差戻しできます。');
        $this->app['auth']->forgetGuards();

        $rejected = $this->requestIn('rejected');
        $this->actingAs($this->approver)->postJson("/api/workflow-requests/{$rejected}/reject", ['reason' => 'x'])
            ->assertJsonPath('message', '提出済みの申請のみ却下できます。');
    }
}
