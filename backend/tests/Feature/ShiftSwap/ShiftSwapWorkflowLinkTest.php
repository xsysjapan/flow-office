<?php

namespace Tests\Feature\ShiftSwap;

use App\Domain\ShiftSwap\Projectors\ShiftSwapWorkflowLinkProjector;
use App\Domain\ShiftSwap\Reactors\CancelShiftSwapRequestOnWorkflowRequestCancelledReactor;
use App\Domain\ShiftSwap\Reactors\ShiftSwapApprovalOnWorkflowRequestApprovedReactor;
use App\Domain\ShiftSwap\Reactors\ShiftSwapReturnOnWorkflowRequestReturnedReactor;
use App\Domain\Workflow\Events\WorkflowRequestApproved;
use App\Domain\Workflow\Events\WorkflowRequestCancelled;
use App\Domain\Workflow\Events\WorkflowRequestDrafted;
use App\Domain\Workflow\Events\WorkflowRequestReturned;
use App\Models\ShiftSwapWorkflowLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Spatie\EventSourcing\StoredEvents\Models\EloquentStoredEvent;
use Tests\TestCase;

/**
 * 振替休日文脈の対応表(shift_swap_workflow_links)の検証。
 * 起票からの作成は ShiftSwapRequestTest の test_the_workflow_link_is_created_on_draft_and_replay_rebuilds_the_same_row で確かめる。
 */
class ShiftSwapWorkflowLinkTest extends TestCase
{
    use RefreshDatabase;

    private function drafted(string $workflowRequestId, ?string $subjectType, ?string $subjectId): WorkflowRequestDrafted
    {
        return (new WorkflowRequestDrafted(
            requestTypeId: null,
            requestTypeCode: null,
            applicantUserId: (string) Str::uuid(),
            title: '振替休日',
            formData: [],
            approverUserId: (string) Str::uuid(),
            subjectType: $subjectType,
            subjectId: $subjectId,
        ))->setAggregateRootUuid($workflowRequestId);
    }

    public function test_only_a_shift_swap_request_subject_creates_a_link_and_reprocessing_keeps_one_row(): void
    {
        $workflowRequestId = (string) Str::uuid();
        $shiftSwapRequestId = (string) Str::uuid();
        $projector = app(ShiftSwapWorkflowLinkProjector::class);

        $projector->onWorkflowRequestDrafted($this->drafted($workflowRequestId, 'shift_swap_request', $shiftSwapRequestId));
        $projector->onWorkflowRequestDrafted($this->drafted($workflowRequestId, 'shift_swap_request', $shiftSwapRequestId));
        $projector->onWorkflowRequestDrafted($this->drafted((string) Str::uuid(), 'expense_claim', (string) Str::uuid()));
        $projector->onWorkflowRequestDrafted($this->drafted((string) Str::uuid(), null, null));

        $this->assertDatabaseHas('shift_swap_workflow_links', [
            'workflow_request_id' => $workflowRequestId,
            'shift_swap_request_id' => $shiftSwapRequestId,
        ]);
        $this->assertSame(1, ShiftSwapWorkflowLink::query()->count());
    }

    public function test_approval_return_and_cancel_reactors_do_nothing_for_a_workflow_without_a_link(): void
    {
        $unknownWorkflowRequestId = (string) Str::uuid();
        $eventsBefore = EloquentStoredEvent::query()->count();

        app(ShiftSwapApprovalOnWorkflowRequestApprovedReactor::class)
            ->onWorkflowRequestApproved((new WorkflowRequestApproved((string) Str::uuid()))->setAggregateRootUuid($unknownWorkflowRequestId));
        app(ShiftSwapReturnOnWorkflowRequestReturnedReactor::class)
            ->onWorkflowRequestReturned((new WorkflowRequestReturned((string) Str::uuid(), '差戻し'))->setAggregateRootUuid($unknownWorkflowRequestId));
        app(CancelShiftSwapRequestOnWorkflowRequestCancelledReactor::class)
            ->onWorkflowRequestCancelled((new WorkflowRequestCancelled((string) Str::uuid(), '取消'))->setAggregateRootUuid($unknownWorkflowRequestId));

        $this->assertSame($eventsBefore, EloquentStoredEvent::query()->count());
    }
}
