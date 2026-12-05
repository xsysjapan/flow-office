<?php

namespace Tests\Feature\Workflow;

use App\Models\LeaveRequestWorkflowLink;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\Support\ApprovesWorkflowRequests;
use Tests\TestCase;

/**
 * テスト用ヘルパー ApprovesWorkflowRequests の動作確認(対応表の引き当てと、対応が無い・未対応の種別での失敗)。
 * 経費・月次・振替の実際の承認・差戻しは各 WorkflowRequestId テストが通す。
 */
class ApprovesWorkflowRequestsHelperTest extends TestCase
{
    use ApprovesWorkflowRequests;
    use RefreshDatabase;

    public function test_it_resolves_the_workflow_request_id_from_the_leave_link_table_by_kind(): void
    {
        $leaveRequestId = (string) Str::uuid();
        $workflowRequestId = (string) Str::uuid();
        LeaveRequestWorkflowLink::query()->create([
            'workflow_request_id' => $workflowRequestId, 'leave_kind' => LeaveRequestWorkflowLink::KIND_SPECIAL,
            'leave_request_id' => $leaveRequestId, 'purpose' => LeaveRequestWorkflowLink::PURPOSE_REQUEST,
        ]);

        $this->assertSame($workflowRequestId, $this->workflowRequestIdFor('special_leave_request', $leaveRequestId));
        $this->assertSame($workflowRequestId, $this->workflowRequestIdFor('special_leave', $leaveRequestId));
        $this->expectException(InvalidArgumentException::class);
        $this->workflowRequestIdFor('paid_leave_request', $leaveRequestId);
    }

    public function test_it_fails_for_a_subject_without_a_link_and_for_an_unknown_type(): void
    {
        try {
            $this->approveRequest('expense_claim', (string) Str::uuid(), User::factory()->create());
            $this->fail('対応表に行が無ければ失敗する');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('対応表', $e->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $this->workflowRequestIdFor('unknown', (string) Str::uuid());
    }
}
