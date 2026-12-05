<?php

namespace Tests\Feature\Leave;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\LeaveRequestLink\LeaveRequestWorkflowLinks;
use App\Domain\PaidLeave\Commands\CancelPaidLeaveRequest;
use App\Domain\PaidLeaveAccount\Commands\GrantPaidLeave;
use App\Domain\Workflow\Commands\DraftWorkflowRequest;
use App\Models\AttendanceDay;
use App\Models\AttendanceDayLeave;
use App\Models\CompensatoryLeaveGrant;
use App\Models\LeaveAttendanceRateLeave;
use App\Models\PaidLeaveGrant;
use App\Models\PaidLeaveRequest;
use App\Models\PaidLeaveUsage;
use App\Models\Role;
use App\Models\SpecialLeaveGrant;
use App\Models\SpecialLeaveRequest;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\WorkflowRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\CompensatoryLeave\CompensatoryLeaveTestHelpers;
use Tests\Feature\SpecialLeave\SpecialLeaveTestHelpers;
use Tests\Support\AssertsSingleTopLevelCommand;
use Tests\TestCase;
use Tests\Support\CreatesSpecialLeaveTypes;
use Tests\Support\GrantsApprovalPermission;

/**
 * 承認済みの休暇の取消を、承認の設定に従って取消の申請にする(段階③c)の業務シナリオテスト(domain-testスキル。
 * UI非依存、SQLite+Eloquent)。有給を主に、特別休暇・代休も同じ流れを確かめる。
 *
 * 取消の申請は休暇の申請とは別のワークフロー(subject_type=*_leave_cancellation)で、承認で休暇が取り消され
 * 残数・勤怠・出勤率の入力ビューが戻り、差戻し・取下げでは休暇が承認済みのまま残ること、取消の申請の連鎖が
 * 元の休暇の申請の連鎖(差戻し・取消・承認)に作用しないこと(設計レビューH4)を、操作から全文脈の状態までを通して確かめる。
 */
class LeaveCancellationRequestScenarioTest extends TestCase
{
    use CreatesSpecialLeaveTypes;

    use AssertsSingleTopLevelCommand;
    use CompensatoryLeaveTestHelpers;
    use GrantsApprovalPermission;
    use RefreshDatabase;
    use SpecialLeaveTestHelpers;

    private const DATES = ['2026-08-10', '2026-08-11', '2026-08-12'];

    private User $employee;

    private User $approver;

    protected function setUp(): void
    {
        parent::setUp();

        $this->employee = User::factory()->create();
        $this->approver = User::factory()->create();
        $workStyle = $this->makeCompensatoryWorkStyle();
        foreach (['2026-07-31', '2026-08-10', '2026-08-11', '2026-08-12', '2026-08-14'] as $date) {
            $this->makeCompensatoryWorkingDayShift($this->employee, $workStyle, $date);
        }
        app(CommandBus::class)->dispatch(new GrantPaidLeave($this->employee->id, '2025-07-01', '2027-06-30', 10.0, null));
    }

    // ---- 承認が必要な設定: 取消の申請 → 承認で休暇の取消 ----

    public function test_approving_the_cancellation_request_cancels_the_leave_and_restores_every_context(): void
    {
        $requestId = $this->approvedPaidLeave();
        $this->assertEqualsWithDelta(7.0, $this->remaining(), 0.0001);
        $this->assertSame(3, AttendanceDay::query()->where('user_id', $this->employee->id)->count());

        $bus = $this->recordCommands();
        $response = $this->actingAs($this->employee)->postJson("/api/paid-leave/requests/{$requestId}/cancellation-requests", [
            'approver_user_id' => $this->approver->id, 'reason' => '予定変更',
        ])->assertCreated();
        $this->assertSingleTopLevelCommand($bus, DraftWorkflowRequest::class);

        $cancellationId = $this->cancellationWorkflowId($requestId);
        $response->assertJsonPath('id', $requestId)->assertJsonPath('status', 'approved')
            ->assertJsonPath('cancellation.workflow_request_id', $cancellationId)->assertJsonPath('cancellation.status', 'submitted');

        // 申請中: 取消の申請のワークフローは申請中、休暇は承認済みのまま・残数もそのまま。
        $workflow = WorkflowRequest::query()->findOrFail($cancellationId);
        $this->assertSame('paid_leave_cancellation', $workflow->subject_type);
        $this->assertSame('submitted', $workflow->status);
        $this->assertSame($this->approver->id, $workflow->approver_user_id);
        $this->assertSame('approved', PaidLeaveRequest::query()->findOrFail($requestId)->status);
        $this->assertEqualsWithDelta(7.0, $this->remaining(), 0.0001);

        // 承認者の画面: 取消の申請の内容(元の休暇の期間・種類・日数)。
        $this->actingAs($this->approver)->getJson("/api/workflow-requests/{$cancellationId}")->assertOk()
            ->assertJsonPath('subject_type', 'paid_leave_cancellation')
            ->assertJsonPath('subject_summary.dates', self::DATES)->assertJsonPath('subject_summary.requested_days', 3)
            ->assertJsonPath('subject.type', 'paid_leave_cancellation')->assertJsonPath('subject.id', $requestId)
            ->assertJsonPath('subject.cancellation.status', 'submitted');

        $this->actingAs($this->approver)->postJson("/api/workflow-requests/{$cancellationId}/approve")->assertOk();

        // 休暇の取消: 申請は取消済み・取消の理由は専用の文言、残数は戻り、休暇ビュー・出勤率の入力から外れ、勤怠日も消える。
        $this->assertSame('cancelled', PaidLeaveRequest::query()->findOrFail($requestId)->status);
        $this->assertSame('approved', WorkflowRequest::query()->findOrFail($cancellationId)->status);
        $this->assertSame('approved', WorkflowRequest::query()->where('subject_type', 'paid_leave_request')->where('subject_id', $requestId)->value('status'));
        $cancelled = DB::table('stored_events')->where('aggregate_uuid', $requestId)->where('event_class', 'paid_leave_request.cancelled')->get();
        $this->assertCount(1, $cancelled);
        $this->assertSame('取消の申請の承認による取消', json_decode($cancelled[0]->event_properties, true)['reason']);
        $this->assertSame(['cancellation_requested', 'cancellation_ended'], $this->eventSuffixes($requestId, ['paid_leave_request.cancellation_requested', 'paid_leave_request.cancellation_ended']));
        $this->assertEqualsWithDelta(10.0, $this->remaining(), 0.0001);
        $this->assertSame(0, PaidLeaveUsage::query()->where('paid_leave_request_id', $requestId)->where('is_cancelled', false)->count());
        $this->assertSame(3, AttendanceDayLeave::query()->where('leave_request_id', $requestId)->where('request_status', 'cancelled')->count());
        $this->assertSame(0, AttendanceDayLeave::query()->where('leave_request_id', $requestId)->whereNotNull('cancellation_status')->count());
        $this->assertSame(3, LeaveAttendanceRateLeave::query()->where('leave_request_id', $requestId)->where('request_status', 'cancelled')->count());
        $this->assertSame(0, AttendanceDay::query()->where('user_id', $this->employee->id)->count());

        // 一覧の応答: 取消の申請の最新(approved)。
        $this->actingAs($this->employee)->getJson('/api/paid-leave/requests/mine')->assertOk()
            ->assertJsonPath('data.0.status', 'cancelled')->assertJsonPath('data.0.cancellation.status', 'approved')
            ->assertJsonPath('data.0.cancellation.workflow_request_id', $cancellationId);
    }

    public function test_returning_the_cancellation_request_keeps_the_leave_as_it_is_and_allows_a_new_cancellation_request(): void
    {
        $requestId = $this->approvedPaidLeave();
        $cancellationId = $this->requestCancellation($requestId);

        $this->actingAs($this->approver)->postJson("/api/workflow-requests/{$cancellationId}/return", ['comment' => '日程を見直してください'])->assertOk();

        $this->assertLeaveUntouched($requestId, $cancellationId, 'returned');
        $this->actingAs($this->employee)->getJson('/api/paid-leave/requests/mine')->assertJsonPath('data.0.cancellation.status', 'returned');

        // 差戻しは最終。新しい取消の申請は新しいワークフロー。
        $second = $this->requestCancellation($requestId);
        $this->assertNotSame($cancellationId, $second);
        $this->assertSame('submitted', WorkflowRequest::query()->findOrFail($second)->status);
        $this->assertSame('returned', WorkflowRequest::query()->findOrFail($cancellationId)->status);
        $this->actingAs($this->employee)->getJson('/api/paid-leave/requests/mine')->assertJsonPath('data.0.cancellation.workflow_request_id', $second)->assertJsonPath('data.0.cancellation.status', 'submitted');
    }

    public function test_withdrawing_the_cancellation_request_keeps_the_leave_as_it_is(): void
    {
        $requestId = $this->approvedPaidLeave();
        $cancellationId = $this->requestCancellation($requestId);

        $this->actingAs($this->employee)->postJson("/api/workflow-requests/{$cancellationId}/cancel", ['reason' => '取りやめ'])->assertOk();

        $this->assertLeaveUntouched($requestId, $cancellationId, 'cancelled');
    }

    public function test_a_second_cancellation_request_is_rejected_while_one_is_pending_and_leaves_nothing_behind(): void
    {
        $requestId = $this->approvedPaidLeave();
        $this->requestCancellation($requestId);
        $before = $this->state();

        $this->actingAs($this->employee)->postJson("/api/paid-leave/requests/{$requestId}/cancellation-requests", ['approver_user_id' => $this->approver->id])
            ->assertStatus(422);

        $this->assertSame($before, $this->state());
    }

    public function test_a_leave_with_a_closed_day_cannot_be_requested_for_cancellation(): void
    {
        $requestId = $this->approvedPaidLeave();
        $this->actingAs($this->employee)->postJson('/api/attendance/months/2026-08/submit', ['approver_user_id' => $this->approver->id])->assertSuccessful();
        $before = $this->state();

        $this->actingAs($this->employee)->postJson("/api/paid-leave/requests/{$requestId}/cancellation-requests", ['approver_user_id' => $this->approver->id])
            ->assertStatus(422);

        $this->assertSame($before, $this->state());
        $this->assertSame('approved', PaidLeaveRequest::query()->findOrFail($requestId)->status);
    }

    public function test_only_an_approved_leave_of_the_applicant_can_be_requested_for_cancellation(): void
    {
        // 申請中の休暇(取消の申請ではなく取り下げ)。
        $submittedId = $this->actingAs($this->employee)->postJson('/api/paid-leave/requests/workflow', [
            'dates' => ['2026-08-14'], 'leave_type' => 'full', 'approver_user_id' => $this->approver->id,
        ])->assertCreated()->json('id');
        $before = $this->state();
        $this->actingAs($this->employee)->postJson("/api/paid-leave/requests/{$submittedId}/cancellation-requests", ['approver_user_id' => $this->approver->id])->assertStatus(422);
        $this->assertSame($before, $this->state());

        // 他人の承認済みの休暇。
        $approvedId = $this->approvedPaidLeave();
        $other = User::factory()->create();
        $this->actingAs($other)->postJson("/api/paid-leave/requests/{$approvedId}/cancellation-requests", ['approver_user_id' => $this->approver->id])->assertStatus(422);
        $this->assertNull($this->cancellationWorkflowIdOrNull($approvedId));

        // 承認者は必須。
        $this->actingAs($this->employee)->postJson("/api/paid-leave/requests/{$approvedId}/cancellation-requests", [])->assertStatus(422);
    }

    // ---- 承認の設定に従う入口 ----

    public function test_with_approval_required_an_approved_leave_cannot_be_cancelled_directly_but_a_submitted_one_can_be_withdrawn(): void
    {
        $approvedId = $this->approvedPaidLeave();

        $this->actingAs($this->employee)->postJson("/api/paid-leave/requests/{$approvedId}/cancel")
            ->assertStatus(422)->assertJsonPath('message', '承認が必要な休暇の取消は、取消の申請から承認者を指定して申請してください。');
        $this->assertSame('approved', PaidLeaveRequest::query()->findOrFail($approvedId)->status);
        $this->assertEqualsWithDelta(7.0, $this->remaining(), 0.0001);

        // 申請中の取り下げは今までどおり。
        $submittedId = $this->actingAs($this->employee)->postJson('/api/paid-leave/requests/workflow', [
            'dates' => ['2026-08-14'], 'leave_type' => 'full', 'approver_user_id' => $this->approver->id,
        ])->assertCreated()->json('id');
        $this->actingAs($this->employee)->postJson("/api/paid-leave/requests/{$submittedId}/cancel")->assertOk()->assertJsonPath('status', 'cancelled');
    }

    public function test_with_approval_not_required_the_leave_is_cancelled_directly_and_the_cancellation_request_is_rejected(): void
    {
        SystemSetting::current()->update(['paid_leave_requires_approval' => false]);
        $requestId = $this->actingAs($this->employee)->postJson('/api/paid-leave/requests', ['dates' => self::DATES, 'leave_type' => 'full'])->assertCreated()->json('id');
        $this->assertEqualsWithDelta(7.0, $this->remaining(), 0.0001);

        $this->actingAs($this->employee)->postJson("/api/paid-leave/requests/{$requestId}/cancellation-requests", ['approver_user_id' => $this->approver->id])
            ->assertStatus(422)->assertJsonPath('message', '承認が不要な休暇は直接取り消せます。');
        $this->assertNull($this->cancellationWorkflowIdOrNull($requestId));
        $this->assertSame(0, WorkflowRequest::query()->count());

        $bus = $this->recordCommands();
        $this->actingAs($this->employee)->postJson("/api/paid-leave/requests/{$requestId}/cancel")->assertOk()->assertJsonPath('status', 'cancelled');
        $this->assertSingleTopLevelCommand($bus, CancelPaidLeaveRequest::class);
        $this->assertEqualsWithDelta(10.0, $this->remaining(), 0.0001);
    }

    // ---- 管理者の取消: 申請中の取消の申請を自動で取り下げる ----

    public function test_an_admin_cancel_withdraws_the_pending_cancellation_request_automatically(): void
    {
        $requestId = $this->approvedPaidLeave();
        $cancellationId = $this->requestCancellation($requestId);
        $hr = User::factory()->create();
        $this->assignRole($hr, Role::query()->create(['code' => Role::HR_STAFF, 'name' => '人事担当者']));

        $this->actingAs($hr)->postJson("/api/paid-leave/requests/{$requestId}/admin-cancel")->assertOk()->assertJsonPath('status', 'cancelled');

        $this->assertSame('cancelled', WorkflowRequest::query()->findOrFail($cancellationId)->status);
        $this->assertSame('cancelled', PaidLeaveRequest::query()->findOrFail($requestId)->status);
        $this->assertEqualsWithDelta(10.0, $this->remaining(), 0.0001);
        $this->assertSame('cancelled', PaidLeaveRequest::query()->findOrFail($requestId)->cancellation_status);
        $this->assertSame(0, AttendanceDayLeave::query()->where('leave_request_id', $requestId)->whereNotNull('cancellation_status')->count());
        // 終わりのイベントは1回だけ(自動の取り下げの連鎖が冪等)。
        $this->assertSame(1, DB::table('stored_events')->where('aggregate_uuid', $requestId)->where('event_class', 'paid_leave_request.cancellation_ended')->count());
        // 承認済みの休暇の申請のワークフローは変わらない(原則13)。
        $this->assertSame('approved', WorkflowRequest::query()->where('subject_type', 'paid_leave_request')->where('subject_id', $requestId)->value('status'));
    }

    // ---- 月次の提出のガード ----

    public function test_a_month_with_a_pending_cancellation_request_cannot_be_submitted_until_it_ends(): void
    {
        $requestId = $this->approvedPaidLeave();
        $cancellationId = $this->requestCancellation($requestId);

        $this->actingAs($this->employee)->postJson('/api/attendance/months/2026-08/submit', ['approver_user_id' => $this->approver->id])
            ->assertStatus(422);

        $this->actingAs($this->employee)->postJson("/api/workflow-requests/{$cancellationId}/cancel", ['reason' => '取りやめ'])->assertOk();

        $this->actingAs($this->employee)->postJson('/api/attendance/months/2026-08/submit', ['approver_user_id' => $this->approver->id])
            ->assertSuccessful();
    }

    // ---- 勤怠の日の応答 ----

    public function test_the_attendance_day_response_shows_the_pending_cancellation_request(): void
    {
        $requestId = $this->approvedPaidLeave();
        $day = AttendanceDay::query()->where('user_id', $this->employee->id)->whereDate('work_date', '2026-08-11')->firstOrFail();

        $this->assertNull($this->leavesOfDay($day)[0]['cancellation_status']);

        $cancellationId = $this->requestCancellation($requestId);
        $leaves = $this->leavesOfDay($day);
        $this->assertSame('submitted', $leaves[0]['cancellation_status']);
        $this->assertSame('approved', $leaves[0]['request_status']);

        $this->actingAs($this->approver)->postJson("/api/workflow-requests/{$cancellationId}/return", ['comment' => '見直し'])->assertOk();
        $this->assertNull($this->leavesOfDay($day)[0]['cancellation_status']);
    }

    // ---- 自己承認 ----

    public function test_naming_oneself_as_the_approver_cancels_the_leave_on_the_spot(): void
    {
        $requestId = $this->approvedPaidLeave();
        // 自己承認は承認の権限(approval.execute)があるときだけ。
        $this->grantApprovalPermission($this->employee, 'global');

        $this->actingAs($this->employee)->postJson("/api/paid-leave/requests/{$requestId}/cancellation-requests", ['approver_user_id' => $this->employee->id])
            ->assertCreated()->assertJsonPath('status', 'cancelled')->assertJsonPath('cancellation.status', 'approved');

        $this->assertSame('approved', WorkflowRequest::query()->findOrFail($this->cancellationWorkflowId($requestId))->status);
        $this->assertEqualsWithDelta(10.0, $this->remaining(), 0.0001);
        $this->assertSame(0, AttendanceDay::query()->where('user_id', $this->employee->id)->count());
    }

    public function test_naming_oneself_as_the_approver_without_the_permission_is_rejected_and_nothing_changes(): void
    {
        $requestId = $this->approvedPaidLeave();
        $this->actingAs($this->employee);
        $this->revokeApprovalBaseline($this->employee);
        $workflowCount = WorkflowRequest::query()->count();

        $this->postJson("/api/paid-leave/requests/{$requestId}/cancellation-requests", ['approver_user_id' => $this->employee->id])
            ->assertStatus(422)->assertJsonValidationErrors(['approver_user_id']);

        // 連鎖全体が巻き戻り、休暇は承認済みのまま・取消の申請のワークフローも残らない。
        $this->assertSame($workflowCount, WorkflowRequest::query()->count());
        $this->assertNull($this->cancellationWorkflowIdOrNull($requestId));
        $this->assertSame('approved', PaidLeaveRequest::query()->findOrFail($requestId)->status);
        $this->assertEqualsWithDelta(7.0, $this->remaining(), 0.0001);
        $this->assertSame(3, AttendanceDay::query()->where('user_id', $this->employee->id)->count());
    }

    public function test_a_paid_leave_request_naming_oneself_is_rejected_without_the_permission_and_approved_with_it(): void
    {
        $this->actingAs($this->employee);
        $this->revokeApprovalBaseline($this->employee);
        $workflowCount = WorkflowRequest::query()->count();

        $this->postJson('/api/paid-leave/requests/workflow', [
            'dates' => self::DATES, 'leave_type' => 'full', 'approver_user_id' => $this->employee->id,
        ])->assertStatus(422)->assertJsonValidationErrors(['approver_user_id']);

        $this->assertSame($workflowCount, WorkflowRequest::query()->count());
        $this->assertSame(0, PaidLeaveRequest::query()->where('user_id', $this->employee->id)->count());
        $this->assertSame(0, AttendanceDay::query()->where('user_id', $this->employee->id)->count());
        $this->assertEqualsWithDelta(10.0, $this->remaining(), 0.0001);

        $this->grantApprovalPermission($this->employee, 'approval_task');
        $this->postJson('/api/paid-leave/requests/workflow', [
            'dates' => self::DATES, 'leave_type' => 'full', 'approver_user_id' => $this->employee->id,
        ])->assertCreated()->assertJsonPath('status', 'approved');
        $this->assertEqualsWithDelta(7.0, $this->remaining(), 0.0001);
    }

    // ---- H4: 取消の申請のワークフローが元の休暇の申請の連鎖に作用しない ----

    public function test_the_cancellation_workflow_is_linked_as_a_cancellation_only_and_the_request_link_is_unchanged(): void
    {
        $requestId = $this->approvedPaidLeave();
        $requestWorkflowId = (string) WorkflowRequest::query()->where('subject_type', 'paid_leave_request')->where('subject_id', $requestId)->value('id');
        $cancellationId = $this->requestCancellation($requestId);
        $links = app(LeaveRequestWorkflowLinks::class);

        $this->assertNull($links->find($cancellationId));
        $this->assertSame(['leave_kind' => 'paid', 'leave_request_id' => $requestId], $links->findCancellation($cancellationId));
        $this->assertSame(['leave_kind' => 'paid', 'leave_request_id' => $requestId], $links->find($requestWorkflowId));
        $this->assertNull($links->findCancellation($requestWorkflowId));
        $this->assertSame($requestWorkflowId, $links->workflowRequestIdFor('paid', $requestId));
    }

    public function test_returning_the_cancellation_workflow_does_not_return_the_leave_and_the_approve_endpoint_of_the_leave_does_not_touch_the_cancellation(): void
    {
        $requestId = $this->approvedPaidLeave();
        $cancellationId = $this->requestCancellation($requestId);

        $this->actingAs($this->approver)->postJson("/api/workflow-requests/{$cancellationId}/return", ['comment' => '差戻し'])->assertOk();

        // 休暇の申請の差戻し(paid_leave_request.returned)は記録されず、休暇は承認済みのまま。
        $this->assertSame(0, DB::table('stored_events')->where('aggregate_uuid', $requestId)->where('event_class', 'paid_leave_request.returned')->count());
        $this->assertSame(0, DB::table('stored_events')->where('aggregate_uuid', $requestId)->where('event_class', 'paid_leave_request.cancelled')->count());
        $this->assertSame('approved', PaidLeaveRequest::query()->findOrFail($requestId)->status);
    }

    public function test_approving_the_cancellation_workflow_records_exactly_one_cancel_and_no_second_approval_of_the_leave(): void
    {
        $requestId = $this->approvedPaidLeave();
        $cancellationId = $this->requestCancellation($requestId);

        $this->actingAs($this->approver)->postJson("/api/workflow-requests/{$cancellationId}/approve")->assertOk();

        $this->assertSame(1, DB::table('stored_events')->where('aggregate_uuid', $requestId)->where('event_class', 'paid_leave_request.approved')->count());
        $this->assertSame(1, DB::table('stored_events')->where('aggregate_uuid', $requestId)->where('event_class', 'paid_leave_request.cancelled')->count());
        // 承認済みの取消の申請はもう取り下げられない(最終)。
        $this->actingAs($this->employee)->postJson("/api/workflow-requests/{$cancellationId}/cancel", ['reason' => '遅い'])->assertStatus(422);
    }

    // ---- 特別休暇・代休 ----

    public function test_a_special_leave_cancellation_request_follows_the_same_flow(): void
    {
        $type = $this->createSpecialLeaveType(['name' => '誕生日休暇', 'is_active' => true, 'requires_grant' => true]);
        $this->grantSpecialLeave(['user_id' => $this->employee->id, 'special_leave_type_id' => $type->id, 'granted_on' => '2025-07-01', 'expires_on' => '2027-06-30', 'granted_days' => 10]);
        $requestId = $this->actingAs($this->employee)->postJson('/api/special-leave/requests/workflow', [
            'special_leave_type_id' => $type->id, 'dates' => self::DATES, 'leave_type' => 'full', 'approver_user_id' => $this->approver->id,
        ])->assertCreated()->json('id');
        $this->actingAs($this->approver)->postJson("/api/special-leave/requests/{$requestId}/approve")->assertOk();
        $this->assertEqualsWithDelta(7.0, (float) SpecialLeaveGrant::query()->where('user_id', $this->employee->id)->sum('remaining_days'), 0.0001);

        // 承認が必要な設定では直接の取消は拒否される。
        $this->actingAs($this->employee)->postJson("/api/special-leave/requests/{$requestId}/cancel")->assertStatus(422)
            ->assertJsonPath('message', '承認が必要な休暇の取消は、取消の申請から承認者を指定して申請してください。');

        $response = $this->actingAs($this->employee)->postJson("/api/special-leave/requests/{$requestId}/cancellation-requests", ['approver_user_id' => $this->approver->id])
            ->assertCreated()->assertJsonPath('cancellation.status', 'submitted');
        $cancellationId = $response->json('cancellation.workflow_request_id');
        $this->assertSame('special_leave_cancellation', WorkflowRequest::query()->findOrFail($cancellationId)->subject_type);
        // 承認者の画面: subject.type は subject_type と同じ値、項目は元の休暇の申請と同じ(特別休暇は種別名も)。
        $this->actingAs($this->approver)->getJson("/api/workflow-requests/{$cancellationId}")->assertOk()
            ->assertJsonPath('subject.type', 'special_leave_cancellation')->assertJsonPath('subject.id', $requestId)
            ->assertJsonPath('subject.special_leave_type_name', '誕生日休暇')->assertJsonPath('subject.leave_type_label', '全休')
            ->assertJsonPath('subject_summary.special_leave_type_name', '誕生日休暇')->assertJsonPath('subject_summary.dates', self::DATES);

        // 差戻しでは承認済みのまま。2つ目の申請は新しいワークフローで出せる。
        $this->actingAs($this->approver)->postJson("/api/workflow-requests/{$cancellationId}/return", ['comment' => '見直し'])->assertOk();
        $this->assertSame('approved', SpecialLeaveRequest::query()->findOrFail($requestId)->status);
        $secondId = $this->actingAs($this->employee)->postJson("/api/special-leave/requests/{$requestId}/cancellation-requests", ['approver_user_id' => $this->approver->id])
            ->assertCreated()->json('cancellation.workflow_request_id');
        $this->actingAs($this->employee)->postJson("/api/special-leave/requests/{$requestId}/cancellation-requests", ['approver_user_id' => $this->approver->id])->assertStatus(422);

        $this->actingAs($this->approver)->postJson("/api/workflow-requests/{$secondId}/approve")->assertOk();

        $this->assertSame('cancelled', SpecialLeaveRequest::query()->findOrFail($requestId)->status);
        $this->assertEqualsWithDelta(10.0, (float) SpecialLeaveGrant::query()->where('user_id', $this->employee->id)->sum('remaining_days'), 0.0001);
        $this->assertSame(3, AttendanceDayLeave::query()->where('leave_kind', 'special')->where('leave_request_id', $requestId)->where('request_status', 'cancelled')->count());
    }

    public function test_a_compensatory_leave_cancellation_request_follows_the_same_flow(): void
    {
        $grant = $this->holidayWorkGrantedAndConfirmed($this->employee);
        $requestId = $this->requestCompensatoryLeave($this->employee, $this->approver, '2026-09-10');
        $this->actingAs($this->approver)->postJson("/api/compensatory-leave/requests/{$requestId}/approve")->assertOk();
        $this->assertEquals(0.0, (float) $grant->refresh()->remaining_days);

        $this->actingAs($this->employee)->postJson("/api/compensatory-leave/requests/{$requestId}/cancel")->assertStatus(422)
            ->assertJsonPath('message', '承認が必要な休暇の取消は、取消の申請から承認者を指定して申請してください。');

        $cancellationId = $this->actingAs($this->employee)->postJson("/api/compensatory-leave/requests/{$requestId}/cancellation-requests", ['approver_user_id' => $this->approver->id])
            ->assertCreated()->assertJsonPath('cancellation.status', 'submitted')->json('cancellation.workflow_request_id');
        $this->assertSame('compensatory_leave_cancellation', WorkflowRequest::query()->findOrFail($cancellationId)->subject_type);
        $this->actingAs($this->approver)->getJson("/api/workflow-requests/{$cancellationId}")->assertOk()
            ->assertJsonPath('subject.type', 'compensatory_leave_cancellation')->assertJsonPath('subject.id', $requestId)
            ->assertJsonPath('subject_summary.leave_type_label', '全休');

        $this->actingAs($this->approver)->postJson("/api/workflow-requests/{$cancellationId}/approve")->assertOk();

        $this->assertEquals(1.0, (float) CompensatoryLeaveGrant::query()->findOrFail($grant->id)->remaining_days);
        $this->assertSame('cancelled', DB::table('compensatory_leave_requests')->where('id', $requestId)->value('status'));
        $this->assertSame('approved', DB::table('compensatory_leave_requests')->where('id', $requestId)->value('cancellation_status'));
        $this->assertSame(1, AttendanceDayLeave::query()->where('leave_kind', 'compensatory')->where('leave_request_id', $requestId)->where('request_status', 'cancelled')->count());
    }

    public function test_the_cancellation_request_entrance_is_rejected_for_special_and_compensatory_when_approval_is_not_required(): void
    {
        SystemSetting::current()->update(['special_leave_requires_approval' => false, 'compensatory_leave_requires_approval' => false]);
        $type = $this->createSpecialLeaveType(['name' => '誕生日休暇', 'is_active' => true, 'requires_grant' => true]);
        $this->grantSpecialLeave(['user_id' => $this->employee->id, 'special_leave_type_id' => $type->id, 'granted_on' => '2025-07-01', 'expires_on' => '2027-06-30', 'granted_days' => 10]);
        $requestId = $this->actingAs($this->employee)->postJson('/api/special-leave/requests', ['special_leave_type_id' => $type->id, 'dates' => ['2026-08-10'], 'leave_type' => 'full'])->assertCreated()->json('id');

        $this->actingAs($this->employee)->postJson("/api/special-leave/requests/{$requestId}/cancellation-requests", ['approver_user_id' => $this->approver->id])
            ->assertStatus(422)->assertJsonPath('message', '承認が不要な休暇は直接取り消せます。');
        $this->actingAs($this->employee)->postJson("/api/special-leave/requests/{$requestId}/cancel")->assertOk();
    }

    // ---- ヘルパー ----

    /** 承認が必要な設定(既定)で有給を申請し、承認して承認済みにする。申請IDを返す。 */
    private function approvedPaidLeave(): string
    {
        $requestId = $this->actingAs($this->employee)->postJson('/api/paid-leave/requests/workflow', [
            'dates' => self::DATES, 'leave_type' => 'full', 'approver_user_id' => $this->approver->id,
        ])->assertCreated()->json('id');
        $this->actingAs($this->approver)->postJson("/api/paid-leave/requests/{$requestId}/approve")->assertOk();

        return $requestId;
    }

    /** 取消の申請を出して、そのワークフローIDを返す。 */
    private function requestCancellation(string $requestId): string
    {
        $this->actingAs($this->employee)->postJson("/api/paid-leave/requests/{$requestId}/cancellation-requests", [
            'approver_user_id' => $this->approver->id, 'reason' => '予定変更',
        ])->assertCreated();

        return $this->cancellationWorkflowId($requestId, 'submitted');
    }

    private function cancellationWorkflowId(string $requestId, ?string $status = null): string
    {
        return (string) WorkflowRequest::query()
            ->where('subject_type', 'paid_leave_cancellation')->where('subject_id', $requestId)
            ->when($status !== null, fn ($query) => $query->where('status', $status))
            ->orderByDesc('created_at')->orderByDesc('id')->value('id');
    }

    private function cancellationWorkflowIdOrNull(string $requestId): ?string
    {
        return WorkflowRequest::query()->where('subject_type', 'paid_leave_cancellation')->where('subject_id', $requestId)->value('id');
    }

    private function remaining(): float
    {
        return (float) PaidLeaveGrant::query()->where('user_id', $this->employee->id)->sum('remaining_days');
    }

    /** 取消の申請が差戻し・取下げで終わっても、休暇は承認済みのまま全文脈の状態がそのまま残る。 */
    private function assertLeaveUntouched(string $requestId, string $cancellationId, string $outcome): void
    {
        $this->assertSame($outcome, WorkflowRequest::query()->findOrFail($cancellationId)->status);
        $request = PaidLeaveRequest::query()->findOrFail($requestId);
        $this->assertSame('approved', $request->status);
        $this->assertSame($outcome, $request->cancellation_status);
        $this->assertSame('approved', WorkflowRequest::query()->where('subject_type', 'paid_leave_request')->where('subject_id', $requestId)->value('status'));
        $this->assertEqualsWithDelta(7.0, $this->remaining(), 0.0001);
        $this->assertSame(3, PaidLeaveUsage::query()->where('paid_leave_request_id', $requestId)->where('is_cancelled', false)->where('is_confirmed', true)->count());
        $this->assertSame(3, AttendanceDayLeave::query()->where('leave_request_id', $requestId)->where('request_status', 'approved')->whereNull('cancellation_status')->count());
        $this->assertSame(3, AttendanceDay::query()->where('user_id', $this->employee->id)->count());
        $this->assertSame(0, DB::table('stored_events')->where('aggregate_uuid', $requestId)->where('event_class', 'paid_leave_request.cancelled')->count());
    }

    /** @return list<array<string, mixed>> */
    private function leavesOfDay(AttendanceDay $day): array
    {
        $body = $this->actingAs($this->employee)->getJson("/api/attendance/days/{$day->id}")->assertOk()->json();

        return $body['data']['leaves'] ?? $body['leaves'];
    }

    /**
     * @param  list<string>  $eventClasses
     * @return list<string>
     */
    private function eventSuffixes(string $aggregateUuid, array $eventClasses): array
    {
        return DB::table('stored_events')->where('aggregate_uuid', $aggregateUuid)->whereIn('event_class', $eventClasses)->orderBy('id')->pluck('event_class')
            ->map(fn (string $class) => substr($class, strpos($class, '.') + 1))->all();
    }

    /** 拒否のときに何も変わらないことの比較用の全文脈の状態。 */
    private function state(): array
    {
        return [
            'events' => DB::table('stored_events')->count(),
            'workflows' => WorkflowRequest::query()->count(),
            'requests' => PaidLeaveRequest::query()->orderBy('id')->get(['id', 'status', 'cancellation_workflow_request_id', 'cancellation_status'])->toArray(),
            'usages' => PaidLeaveUsage::query()->count(),
            'leaves' => AttendanceDayLeave::query()->orderBy('id')->get(['leave_request_id', 'request_status', 'cancellation_status'])->toArray(),
            'remaining' => $this->remaining(),
        ];
    }
}
