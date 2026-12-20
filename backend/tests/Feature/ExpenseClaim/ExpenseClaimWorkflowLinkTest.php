<?php

namespace Tests\Feature\ExpenseClaim;

use App\Domain\ExpenseClaim\Projectors\ExpenseClaimWorkflowLinkProjector;
use App\Domain\ExpenseClaim\Reactors\CancelExpenseClaimOnWorkflowRequestCancelledReactor;
use App\Domain\ExpenseClaim\Reactors\ExpenseClaimApprovalOnWorkflowRequestApprovedReactor;
use App\Domain\ExpenseClaim\Reactors\ExpenseClaimReturnOnWorkflowRequestReturnedReactor;
use App\Domain\Workflow\Events\WorkflowRequestApproved;
use App\Domain\Workflow\Events\WorkflowRequestCancelled;
use App\Domain\Workflow\Events\WorkflowRequestDrafted;
use App\Domain\Workflow\Events\WorkflowRequestReturned;
use App\Models\ExpenseCategory;
use App\Models\ExpenseClaimWorkflowLink;
use App\Models\User;
use App\Models\WorkflowRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\EventSourcing\StoredEvents\Models\EloquentStoredEvent;
use Tests\TestCase;
use Tests\Support\GrantsApprovalPermission;

/**
 * 経費精算文脈の対応表(expense_claim_workflow_links)の検証。
 *
 * - ExpenseClaimWorkflowLinkProjector: 起票(workflow_request.drafted)から対応表を作る条件と冪等性。
 * - 提出の経路で対応表ができ、event-sourcing:replayで作り直しても同じ行になること。
 * - 対応の無いワークフローの承認・差戻し・取消では経費精算の Reactor が何もしないこと。
 */
class ExpenseClaimWorkflowLinkTest extends TestCase
{
    use GrantsApprovalPermission;
    use RefreshDatabase;

    private function drafted(string $workflowRequestId, ?string $subjectType, ?string $subjectId): WorkflowRequestDrafted
    {
        return (new WorkflowRequestDrafted(
            requestTypeId: null,
            requestTypeCode: null,
            applicantUserId: (string) Str::uuid(),
            title: '経費精算',
            formData: [],
            approverUserId: (string) Str::uuid(),
            subjectType: $subjectType,
            subjectId: $subjectId,
        ))->setAggregateRootUuid($workflowRequestId);
    }

    public function test_drafted_expense_claim_creates_its_link_and_other_subjects_do_not(): void
    {
        $workflowRequestId = (string) Str::uuid();
        $claimId = (string) Str::uuid();
        $projector = app(ExpenseClaimWorkflowLinkProjector::class);

        $projector->onWorkflowRequestDrafted($this->drafted($workflowRequestId, 'expense_claim', $claimId));
        $projector->onWorkflowRequestDrafted($this->drafted((string) Str::uuid(), 'shift_swap_request', (string) Str::uuid()));
        $projector->onWorkflowRequestDrafted($this->drafted((string) Str::uuid(), 'attendance_month', (string) Str::uuid()));
        $projector->onWorkflowRequestDrafted($this->drafted((string) Str::uuid(), null, null));
        // 同じ起票を2回処理しても1行(冪等)。
        $projector->onWorkflowRequestDrafted($this->drafted($workflowRequestId, 'expense_claim', $claimId));

        $this->assertDatabaseHas('expense_claim_workflow_links', [
            'workflow_request_id' => $workflowRequestId,
            'claim_id' => $claimId,
        ]);
        $this->assertSame(1, ExpenseClaimWorkflowLink::query()->count());
    }

    public function test_submitting_a_claim_creates_its_link_and_replay_rebuilds_the_same_rows(): void
    {
        $employee = User::factory()->create();
        $approver = $this->createApprover();
        $category = ExpenseCategory::query()->create([
            'code' => 'transportation', 'name' => '交通費',
            'evidence_type_default' => ExpenseCategory::EVIDENCE_FACT_REFERENCE_AVAILABLE,
        ]);

        $claimId = $this->actingAs($employee)->postJson('/api/expense-claims')->json('id');
        $this->actingAs($employee)->postJson("/api/expense-claims/{$claimId}/items", [
            'category_id' => $category->id, 'amount' => 500,
        ])->assertCreated();
        $this->actingAs($employee)->postJson("/api/expense-claims/{$claimId}/submit", [
            'approver_user_id' => $approver->id,
        ])->assertOk();

        $workflowRequestId = WorkflowRequest::query()->where('subject_id', $claimId)->value('id');
        $this->assertDatabaseHas('expense_claim_workflow_links', [
            'workflow_request_id' => $workflowRequestId,
            'claim_id' => $claimId,
        ]);

        $before = ExpenseClaimWorkflowLink::query()->orderBy('workflow_request_id')
            ->get(['workflow_request_id', 'claim_id'])->map->getAttributes()->values()->all();

        DB::table('expense_claim_workflow_links')->delete();
        Artisan::call('event-sourcing:replay', ['projector' => [ExpenseClaimWorkflowLinkProjector::class], '--force' => true]);

        $after = ExpenseClaimWorkflowLink::query()->orderBy('workflow_request_id')
            ->get(['workflow_request_id', 'claim_id'])->map->getAttributes()->values()->all();
        $this->assertSame($before, $after);
    }

    public function test_approval_return_and_cancel_reactors_do_nothing_for_a_workflow_without_a_link(): void
    {
        $unknownWorkflowRequestId = (string) Str::uuid();
        $eventsBefore = EloquentStoredEvent::query()->count();

        app(ExpenseClaimApprovalOnWorkflowRequestApprovedReactor::class)
            ->onWorkflowRequestApproved((new WorkflowRequestApproved((string) Str::uuid()))->setAggregateRootUuid($unknownWorkflowRequestId));
        app(ExpenseClaimReturnOnWorkflowRequestReturnedReactor::class)
            ->onWorkflowRequestReturned((new WorkflowRequestReturned((string) Str::uuid(), '差戻し'))->setAggregateRootUuid($unknownWorkflowRequestId));
        app(CancelExpenseClaimOnWorkflowRequestCancelledReactor::class)
            ->onWorkflowRequestCancelled((new WorkflowRequestCancelled((string) Str::uuid(), '取消'))->setAggregateRootUuid($unknownWorkflowRequestId));

        $this->assertSame($eventsBefore, EloquentStoredEvent::query()->count());
    }
}
