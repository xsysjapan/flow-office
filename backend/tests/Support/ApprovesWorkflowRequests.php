<?php

namespace Tests\Support;

use App\Models\AttendanceMonthWorkflowLink;
use App\Models\ExpenseClaimWorkflowLink;
use App\Models\LeaveRequestWorkflowLink;
use App\Models\ShiftSwapWorkflowLink;
use App\Models\User;
use Illuminate\Testing\TestResponse;
use InvalidArgumentException;

/**
 * 承認・差戻しを共通の承認API(POST /api/workflow-requests/{id}/approve|return)で行うテスト用ヘルパー。
 * 対象(経費・月次勤怠・振替・休暇)のIDから、各文脈の対応表(読み取りのみ)でワークフローIDを引いて呼ぶ。
 * 対応表を書かない(状態はCommand/APIで作る)。対応が無ければ失敗させる。
 *
 * $subjectType(workflow_request.drafted の subject_type。括弧内は短縮名)と引く対応表:
 *
 * | subjectType                                    | 対応表                                   | 対象IDの列                    | 最新の決め方          |
 * |------------------------------------------------|------------------------------------------|-------------------------------|-----------------------|
 * | expense_claim                                  | expense_claim_workflow_links             | claim_id                      | stored_event_id 最大   |
 * | attendance_month                               | attendance_month_workflow_links          | attendance_month_id           | stored_event_id 最大   |
 * | shift_swap_request (shift_swap)                | shift_swap_workflow_links                | shift_swap_request_id         | 1:1                   |
 * | paid_leave_request (paid_leave)                | leave_request_workflow_links(kind=paid)         | leave_request_id(purpose=request) | 1:1          |
 * | special_leave_request (special_leave)          | leave_request_workflow_links(kind=special)      | leave_request_id(purpose=request) | 1:1          |
 * | compensatory_leave_request (compensatory_leave)| leave_request_workflow_links(kind=compensatory) | leave_request_id(purpose=request) | 1:1          |
 *
 * $actor を省略すると、直前の actingAs() の利用者のまま呼ぶ。
 * 差戻しのコメントは必須(API仕様)。省略時は '差戻し'。
 */
trait ApprovesWorkflowRequests
{
    protected function approveRequest(string $subjectType, string $subjectId, ?User $actor = null): TestResponse
    {
        return $this->actingAsIfGiven($actor)->postJson(
            '/api/workflow-requests/'.$this->workflowRequestIdFor($subjectType, $subjectId).'/approve',
        );
    }

    protected function returnRequest(string $subjectType, string $subjectId, ?User $actor = null, string $comment = '差戻し'): TestResponse
    {
        return $this->actingAsIfGiven($actor)->postJson(
            '/api/workflow-requests/'.$this->workflowRequestIdFor($subjectType, $subjectId).'/return',
            ['comment' => $comment],
        );
    }

    /**
     * 対応表(読み取りのみ)から、対象の最新のワークフローIDを引く。
     */
    protected function workflowRequestIdFor(string $subjectType, string $subjectId): string
    {
        $leaveKinds = [
            'paid_leave_request' => LeaveRequestWorkflowLink::KIND_PAID,
            'paid_leave' => LeaveRequestWorkflowLink::KIND_PAID,
            'special_leave_request' => LeaveRequestWorkflowLink::KIND_SPECIAL,
            'special_leave' => LeaveRequestWorkflowLink::KIND_SPECIAL,
            'compensatory_leave_request' => LeaveRequestWorkflowLink::KIND_COMPENSATORY,
            'compensatory_leave' => LeaveRequestWorkflowLink::KIND_COMPENSATORY,
        ];

        if ($subjectType === 'expense_claim') {
            $id = ExpenseClaimWorkflowLink::query()->where('claim_id', $subjectId)
                ->orderByDesc('stored_event_id')->orderByDesc('workflow_request_id')->value('workflow_request_id');
        } elseif ($subjectType === 'attendance_month') {
            $id = AttendanceMonthWorkflowLink::query()->where('attendance_month_id', $subjectId)
                ->orderByDesc('stored_event_id')->orderByDesc('workflow_request_id')->value('workflow_request_id');
        } elseif ($subjectType === 'shift_swap_request' || $subjectType === 'shift_swap') {
            $id = ShiftSwapWorkflowLink::query()->where('shift_swap_request_id', $subjectId)->value('workflow_request_id');
        } elseif (isset($leaveKinds[$subjectType])) {
            $id = LeaveRequestWorkflowLink::query()
                ->where('leave_kind', $leaveKinds[$subjectType])
                ->where('leave_request_id', $subjectId)
                ->where('purpose', LeaveRequestWorkflowLink::PURPOSE_REQUEST)
                ->value('workflow_request_id');
        } else {
            throw new InvalidArgumentException("未対応の subjectType: {$subjectType}");
        }

        if ($id === null) {
            throw new InvalidArgumentException("対応表にワークフローIDが無い: {$subjectType} {$subjectId}");
        }

        return (string) $id;
    }

    private function actingAsIfGiven(?User $actor): static
    {
        return $actor === null ? $this : $this->actingAs($actor);
    }
}
