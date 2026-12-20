<?php

namespace Tests\Feature\Leave;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\PaidLeaveAccount\Commands\GrantPaidLeave;
use App\Models\User;
use App\Models\WorkflowRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\CompensatoryLeave\CompensatoryLeaveTestHelpers;
use Tests\Feature\SpecialLeave\SpecialLeaveTestHelpers;
use Tests\Support\CreatesSpecialLeaveTypes;
use Tests\Support\ApprovesWorkflowRequests;
use Tests\TestCase;
use Tests\Support\GrantsApprovalPermission;

/**
 * 取消の申請のワークフローの subject(承認者向けの詳細)が、取消の理由(cancellation_reason)と
 * 元の休暇の理由(reason)を別々に返すことを、取消の申請の操作(APIのみ)から確かめる(有給・特別休暇・代休の3種)。
 * 取消の理由は取消の申請のform_data.reasonが正で、元の休暇の理由は元の休暇の申請の理由のまま変えない。
 */
class LeaveCancellationReasonTest extends TestCase
{
    use GrantsApprovalPermission;
    use ApprovesWorkflowRequests;
    use CompensatoryLeaveTestHelpers;
    use CreatesSpecialLeaveTypes;
    use RefreshDatabase;
    use SpecialLeaveTestHelpers;

    private const DATES = ['2026-08-10', '2026-08-11', '2026-08-12'];

    private User $employee;

    private User $approver;

    protected function setUp(): void
    {
        parent::setUp();

        $this->employee = User::factory()->create();
        $this->approver = $this->createApprover();
        $workStyle = $this->makeCompensatoryWorkStyle();
        foreach (['2026-07-31', '2026-08-10', '2026-08-11', '2026-08-12', '2026-08-14'] as $date) {
            $this->makeCompensatoryWorkingDayShift($this->employee, $workStyle, $date);
        }
        app(CommandBus::class)->dispatch(new GrantPaidLeave($this->employee->id, '2025-07-01', '2027-06-30', 10.0, null));
    }

    public function test_paid_leave_cancellation_subject_returns_the_cancellation_reason_and_the_original_reason(): void
    {
        $requestId = $this->actingAs($this->employee)->postJson('/api/paid-leave/requests/workflow', [
            'dates' => self::DATES, 'leave_type' => 'full', 'approver_user_id' => $this->approver->id, 'reason' => '私用のため',
        ])->assertCreated()->json('id');
        $this->approveRequest('paid_leave', $requestId, $this->approver)->assertOk();

        $cancellationId = $this->actingAs($this->employee)->postJson("/api/paid-leave/requests/{$requestId}/cancellation-requests", [
            'approver_user_id' => $this->approver->id, 'reason' => '予定変更',
        ])->assertCreated()->json('cancellation.workflow_request_id');

        $this->assertCancellationSubject($cancellationId, 'paid_leave_cancellation', '予定変更', '私用のため');
    }

    public function test_special_leave_cancellation_subject_returns_the_cancellation_reason_and_the_original_reason(): void
    {
        $typeId = $this->specialLeaveTypeId();
        $requestId = $this->actingAs($this->employee)->postJson('/api/special-leave/requests/workflow', [
            'special_leave_type_id' => $typeId, 'dates' => self::DATES, 'leave_type' => 'full',
            'approver_user_id' => $this->approver->id, 'reason' => '慶事のため',
        ])->assertCreated()->json('id');
        $this->approveRequest('special_leave', $requestId, $this->approver)->assertOk();

        $cancellationId = $this->actingAs($this->employee)->postJson("/api/special-leave/requests/{$requestId}/cancellation-requests", [
            'approver_user_id' => $this->approver->id, 'reason' => '日程の変更',
        ])->assertCreated()->json('cancellation.workflow_request_id');

        $this->assertCancellationSubject($cancellationId, 'special_leave_cancellation', '日程の変更', '慶事のため');
    }

    public function test_compensatory_leave_cancellation_subject_returns_the_cancellation_reason_and_the_original_reason(): void
    {
        $this->holidayWorkGrantedAndConfirmed($this->employee);
        $requestId = $this->requestCompensatoryLeave($this->employee, $this->approver, '2026-09-10', 'full', ['reason' => '休日出勤の振替']);
        $this->approveRequest('compensatory_leave', $requestId, $this->approver)->assertOk();

        $cancellationId = $this->actingAs($this->employee)->postJson("/api/compensatory-leave/requests/{$requestId}/cancellation-requests", [
            'approver_user_id' => $this->approver->id, 'reason' => '取消の理由(代休)',
        ])->assertCreated()->json('cancellation.workflow_request_id');

        $this->assertCancellationSubject($cancellationId, 'compensatory_leave_cancellation', '取消の理由(代休)', '休日出勤の振替');
    }

    public function test_cancellation_reason_is_null_when_the_cancellation_request_has_no_reason(): void
    {
        $requestId = $this->actingAs($this->employee)->postJson('/api/paid-leave/requests/workflow', [
            'dates' => self::DATES, 'leave_type' => 'full', 'approver_user_id' => $this->approver->id, 'reason' => '私用のため',
        ])->assertCreated()->json('id');
        $this->approveRequest('paid_leave', $requestId, $this->approver)->assertOk();

        $cancellationId = $this->actingAs($this->employee)->postJson("/api/paid-leave/requests/{$requestId}/cancellation-requests", [
            'approver_user_id' => $this->approver->id,
        ])->assertCreated()->json('cancellation.workflow_request_id');

        $this->assertCancellationSubject($cancellationId, 'paid_leave_cancellation', null, '私用のため');
    }

    public function test_the_leave_request_subject_itself_has_no_cancellation_reason(): void
    {
        $requestId = $this->actingAs($this->employee)->postJson('/api/paid-leave/requests/workflow', [
            'dates' => self::DATES, 'leave_type' => 'full', 'approver_user_id' => $this->approver->id, 'reason' => '私用のため',
        ])->assertCreated()->json('id');

        $originalWorkflowId = (string) WorkflowRequest::query()
            ->where('subject_type', 'paid_leave_request')->where('subject_id', $requestId)->value('id');

        $response = $this->actingAs($this->approver)->getJson("/api/workflow-requests/{$originalWorkflowId}")->assertOk();
        $this->assertArrayNotHasKey('cancellation_reason', $response->json('subject'));
        $this->assertSame('私用のため', $response->json('subject.reason'));
    }

    /** 承認者向けの取消の申請の詳細で、取消の理由と元の休暇の理由が別々に返ること。 */
    private function assertCancellationSubject(string $cancellationId, string $subjectType, ?string $cancellationReason, string $originalReason): void
    {
        $response = $this->actingAs($this->approver)->getJson("/api/workflow-requests/{$cancellationId}")->assertOk()
            ->assertJsonPath('subject.type', $subjectType);

        $this->assertSame($cancellationReason, $response->json('subject.cancellation_reason'));
        $this->assertSame($originalReason, $response->json('subject.reason'));
    }

    private function specialLeaveTypeId(): string
    {
        $type = $this->createSpecialLeaveType(['name' => '誕生日休暇', 'is_active' => true, 'requires_grant' => true]);
        $this->grantSpecialLeave(['user_id' => $this->employee->id, 'special_leave_type_id' => $type->id, 'granted_on' => '2025-07-01', 'expires_on' => '2027-06-30', 'granted_days' => 10]);

        return $type->id;
    }
}
