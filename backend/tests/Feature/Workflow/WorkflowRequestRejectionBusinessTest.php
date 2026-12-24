<?php

namespace Tests\Feature\Workflow;

use App\Domain\Attendance\Aggregates\EmployeeCalendarEntryAggregate;
use App\Domain\EventSourcing\CommandBus;
use App\Domain\PaidLeaveAccount\Commands\GrantPaidLeave;
use App\Models\AttendanceDay;
use App\Models\AttendanceDayLeave;
use App\Models\AttendanceMonth;
use App\Models\AttendanceMonthStatus;
use App\Models\BackOfficeTask;
use App\Models\CompanyCalendar;
use App\Models\CompensatoryLeaveGrant;
use App\Models\CompensatoryLeaveRequest;
use App\Models\ExpenseCategory;
use App\Models\ExpenseClaim;
use App\Models\ExpenseClaimStatus;
use App\Models\PaidLeaveGrant;
use App\Models\PaidLeaveRequest;
use App\Models\PaidLeaveUsage;
use App\Models\ShiftSwapRequest;
use App\Models\ShiftSwapRequestStatus;
use App\Models\SpecialLeaveGrant;
use App\Models\SpecialLeaveRequest;
use App\Models\User;
use App\Models\WorkflowRequest;
use App\Models\WorkStyle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\CompensatoryLeave\CompensatoryLeaveTestHelpers;
use Tests\Feature\SpecialLeave\SpecialLeaveTestHelpers;
use Tests\Support\ApprovesWorkflowRequests;
use Tests\Support\CreatesSpecialLeaveTypes;
use Tests\Support\GrantsApprovalPermission;
use Tests\TestCase;

/**
 * 業務と連携した申請を承認者が却下すると、業務側は差戻しと同じ結果になる(changeset 20261224-rejection-final-state
 * 決定1: 新しい状態は作らない)。月次勤怠・経費・有給・特別休暇・代休・振替の各業務で、同じ条件のデータを
 * 「差戻し」と「却下」にかけ、業務側の状態(休暇の消化・残数・勤怠・申請の状態)が一致することを確かめる。
 * 操作はHTTP API(UIに依存しない)。ワークフロー側の状態は却下(rejected)だけが違う。
 *
 * 取消の申請の却下・再申請・MCP・連携(限定トークン)の判定は WorkflowRequestRejectionResubmissionTest で確かめる。
 */
class WorkflowRequestRejectionBusinessTest extends TestCase
{
    use ApprovesWorkflowRequests;
    use CompensatoryLeaveTestHelpers;
    use CreatesSpecialLeaveTypes;
    use GrantsApprovalPermission;
    use RefreshDatabase;
    use SpecialLeaveTestHelpers;

    private const LEAVE_DATES = ['2026-08-10', '2026-08-11', '2026-08-12'];

    private User $approver;

    private WorkStyle $leaveWorkStyle;

    protected function setUp(): void
    {
        parent::setUp();

        $this->approver = $this->createApprover();
        $this->leaveWorkStyle = $this->makeCompensatoryWorkStyle();
    }

    /** 有給の付与と勤務予定を持つ社員を作る(同じ条件の社員を2人作って比べる)。 */
    private function employeeWithLeaveData(): User
    {
        $employee = User::factory()->create();
        foreach (['2026-07-31', '2026-08-10', '2026-08-11', '2026-08-12', '2026-08-14'] as $date) {
            $this->makeCompensatoryWorkingDayShift($employee, $this->leaveWorkStyle, $date);
        }
        app(CommandBus::class)->dispatch(new GrantPaidLeave($employee->id, '2025-07-01', '2027-06-30', 10.0, null));

        return $employee;
    }

    /** 業務側のワークフローを却下する(承認者本人。理由は必須)。 */
    private function rejectRequest(string $subjectType, string $subjectId, User $actor, string $reason = '今回は認められません'): TestResponse
    {
        return $this->actingAs($actor)->postJson(
            '/api/workflow-requests/'.$this->workflowRequestIdFor($subjectType, $subjectId).'/reject',
            ['reason' => $reason],
        );
    }

    private function workflowStatusOf(string $subjectType, string $subjectId): string
    {
        return (string) WorkflowRequest::query()->findOrFail($this->workflowRequestIdFor($subjectType, $subjectId))->status;
    }

    /** 業務の一覧(mine)の応答から申請を1件取り出す(UIに依存しない応答の形)。 */
    private function mineItem(User $employee, string $path, string $requestId): array
    {
        $body = $this->actingAs($employee)->getJson($path)->assertOk()->json();
        // 有給などは data と meta を持つ(ページ送り)。振替は配列をそのまま返す。
        $items = $body['data'] ?? $body;

        return collect($items)->firstWhere('id', $requestId) ?? throw new \RuntimeException("申請 {$requestId} が一覧に無い");
    }

    /** 月次勤怠の詳細の応答から、月次勤怠(month)を返す。 */
    private function monthApi(User $employee, string $yearMonth): array
    {
        return $this->actingAs($employee)->getJson("/api/attendance/months/{$yearMonth}")->assertOk()->json('month');
    }

    /** @return list<string> */
    private function historyActions(User $employee, string $expenseClaimId): array
    {
        // 履歴は配列をそのまま返す(ラップしない)。
        return collect($this->actingAs($employee)->getJson("/api/expense-claims/{$expenseClaimId}/history")->assertOk()->json())
            ->pluck('action')->all();
    }

    // ---- 有給 ----

    private function submitPaidLeave(User $employee): string
    {
        return $this->actingAs($employee)->postJson('/api/paid-leave/requests/workflow', [
            'dates' => self::LEAVE_DATES, 'leave_type' => 'full', 'approver_user_id' => $this->approver->id,
        ])->assertCreated()->json('id');
    }

    /** @return array<string, mixed> */
    private function paidLeaveBusinessState(User $employee, string $requestId): array
    {
        return [
            'request_status' => PaidLeaveRequest::query()->findOrFail($requestId)->status,
            'remaining' => round((float) PaidLeaveGrant::query()->where('user_id', $employee->id)->sum('remaining_days'), 4),
            'active_usages' => PaidLeaveUsage::query()->where('paid_leave_request_id', $requestId)->where('is_cancelled', false)->count(),
            'attendance_leaves' => AttendanceDayLeave::query()->where('leave_request_id', $requestId)->orderBy('id')->pluck('request_status')->all(),
            'attendance_days' => AttendanceDay::query()->where('user_id', $employee->id)->count(),
        ];
    }

    public function test_rejecting_a_paid_leave_request_gives_the_same_business_result_as_returning_it(): void
    {
        $returned = $this->employeeWithLeaveData();
        $returnedId = $this->submitPaidLeave($returned);
        $this->returnRequest('paid_leave', $returnedId, $this->approver, '日程を見直してください')->assertOk();

        $rejected = $this->employeeWithLeaveData();
        $rejectedId = $this->submitPaidLeave($rejected);
        $this->rejectRequest('paid_leave', $rejectedId, $this->approver)->assertOk()->assertJsonPath('status', 'rejected');

        $this->assertSame($this->paidLeaveBusinessState($returned, $returnedId), $this->paidLeaveBusinessState($rejected, $rejectedId));
        // 休暇の消化が取り消され、残数が戻る。申請は返された状態で終わる。
        $this->assertSame('returned', PaidLeaveRequest::query()->findOrFail($rejectedId)->status);
        $this->assertEqualsWithDelta(10.0, $this->paidLeaveRemainingOf($rejected), 0.0001);
        $this->assertSame(0, PaidLeaveUsage::query()->where('paid_leave_request_id', $rejectedId)->where('is_cancelled', false)->count());
        $this->assertSame('rejected', $this->workflowStatusOf('paid_leave', $rejectedId));
        // 業務側の印: 却下は is_rejection=true(状態は returned のまま)。差戻しは false。
        $this->assertTrue(PaidLeaveRequest::query()->findOrFail($rejectedId)->is_rejection);
        $this->assertFalse(PaidLeaveRequest::query()->findOrFail($returnedId)->is_rejection);
        $this->assertTrue($this->mineItem($rejected, '/api/paid-leave/requests/mine', $rejectedId)['is_rejection']);
        $this->assertFalse($this->mineItem($returned, '/api/paid-leave/requests/mine', $returnedId)['is_rejection']);
    }

    private function paidLeaveRemainingOf(User $employee): float
    {
        return (float) PaidLeaveGrant::query()->where('user_id', $employee->id)->sum('remaining_days');
    }

    // ---- 特別休暇 ----

    public function test_rejecting_a_special_leave_request_gives_the_same_business_result_as_returning_it(): void
    {
        $type = $this->createSpecialLeaveType(['name' => '誕生日休暇', 'is_active' => true, 'requires_grant' => true]);
        $submit = function (User $employee) use ($type): string {
            $this->grantSpecialLeave(['user_id' => $employee->id, 'special_leave_type_id' => $type->id, 'granted_on' => '2025-07-01', 'expires_on' => '2027-06-30', 'granted_days' => 10]);
            foreach (['2026-08-10', '2026-08-11', '2026-08-12'] as $date) {
                $this->makeCompensatoryWorkingDayShift($employee, $this->leaveWorkStyle, $date);
            }

            return $this->actingAs($employee)->postJson('/api/special-leave/requests/workflow', [
                'special_leave_type_id' => $type->id, 'dates' => self::LEAVE_DATES, 'leave_type' => 'full', 'approver_user_id' => $this->approver->id,
            ])->assertCreated()->json('id');
        };
        $state = fn (User $employee, string $requestId): array => [
            'request_status' => SpecialLeaveRequest::query()->findOrFail($requestId)->status,
            'remaining' => round((float) SpecialLeaveGrant::query()->where('user_id', $employee->id)->sum('remaining_days'), 4),
            'attendance_leaves' => AttendanceDayLeave::query()->where('leave_kind', 'special')->where('leave_request_id', $requestId)->orderBy('id')->pluck('request_status')->all(),
        ];

        $returned = User::factory()->create();
        $returnedId = $submit($returned);
        $this->returnRequest('special_leave', $returnedId, $this->approver, '見直し')->assertOk();

        $rejected = User::factory()->create();
        $rejectedId = $submit($rejected);
        $this->rejectRequest('special_leave', $rejectedId, $this->approver)->assertOk();

        $this->assertSame($state($returned, $returnedId), $state($rejected, $rejectedId));
        $this->assertSame('returned', SpecialLeaveRequest::query()->findOrFail($rejectedId)->status);
        $this->assertEqualsWithDelta(10.0, (float) SpecialLeaveGrant::query()->where('user_id', $rejected->id)->sum('remaining_days'), 0.0001);
        $this->assertSame('rejected', $this->workflowStatusOf('special_leave', $rejectedId));
        $this->assertTrue(SpecialLeaveRequest::query()->findOrFail($rejectedId)->is_rejection);
        $this->assertFalse(SpecialLeaveRequest::query()->findOrFail($returnedId)->is_rejection);
        $this->assertTrue($this->mineItem($rejected, '/api/special-leave/requests/mine', $rejectedId)['is_rejection']);
        $this->assertFalse($this->mineItem($returned, '/api/special-leave/requests/mine', $returnedId)['is_rejection']);
    }

    // ---- 代休 ----

    public function test_rejecting_a_compensatory_leave_request_gives_the_same_business_result_as_returning_it(): void
    {
        $returned = User::factory()->create();
        $returnedGrant = $this->holidayWorkGrantedAndConfirmed($returned);
        $returnedId = $this->requestCompensatoryLeave($returned, $this->approver, '2026-09-10');
        $this->returnRequest('compensatory_leave', $returnedId, $this->approver, '見直し')->assertOk();

        $rejected = User::factory()->create();
        $rejectedGrant = $this->holidayWorkGrantedAndConfirmed($rejected);
        $rejectedId = $this->requestCompensatoryLeave($rejected, $this->approver, '2026-09-10');
        $this->rejectRequest('compensatory_leave', $rejectedId, $this->approver)->assertOk()->assertJsonPath('status', 'rejected');

        $state = fn (string $requestId, CompensatoryLeaveGrant $grant): array => [
            'request_status' => DB::table('compensatory_leave_requests')->where('id', $requestId)->value('status'),
            'remaining' => (float) $grant->refresh()->remaining_days,
            'attendance_leaves' => AttendanceDayLeave::query()->where('leave_kind', 'compensatory')->where('leave_request_id', $requestId)->orderBy('id')->pluck('request_status')->all(),
        ];
        $this->assertSame($state($returnedId, $returnedGrant), $state($rejectedId, $rejectedGrant));
        $this->assertSame('returned', DB::table('compensatory_leave_requests')->where('id', $rejectedId)->value('status'));
        $this->assertEquals(1.0, (float) $rejectedGrant->refresh()->remaining_days);
        $this->assertSame('rejected', $this->workflowStatusOf('compensatory_leave', $rejectedId));
        $this->assertTrue(CompensatoryLeaveRequest::query()->findOrFail($rejectedId)->is_rejection);
        $this->assertFalse(CompensatoryLeaveRequest::query()->findOrFail($returnedId)->is_rejection);
        $this->assertTrue($this->mineItem($rejected, '/api/compensatory-leave/requests/mine', $rejectedId)['is_rejection']);
        $this->assertFalse($this->mineItem($returned, '/api/compensatory-leave/requests/mine', $returnedId)['is_rejection']);
    }

    // ---- 有給の取消の申請 ----

    public function test_rejecting_a_paid_leave_cancellation_request_gives_the_same_result_as_returning_it(): void
    {
        $returned = $this->employeeWithLeaveData();
        $returnedId = $this->submitPaidLeave($returned);
        $this->approveRequest('paid_leave', $returnedId, $this->approver)->assertOk();
        $returnedCancellation = $this->requestPaidCancellation($returned, $returnedId);
        $this->actingAs($this->approver)->postJson("/api/workflow-requests/{$returnedCancellation}/return", ['comment' => '見直し'])->assertOk();

        $rejected = $this->employeeWithLeaveData();
        $rejectedId = $this->submitPaidLeave($rejected);
        $this->approveRequest('paid_leave', $rejectedId, $this->approver)->assertOk();
        $rejectedCancellation = $this->requestPaidCancellation($rejected, $rejectedId);
        $this->actingAs($this->approver)->postJson("/api/workflow-requests/{$rejectedCancellation}/reject", ['reason' => '今回は認められません'])
            ->assertOk()->assertJsonPath('status', 'rejected');

        $cancellationState = fn (User $employee, string $requestId): array => [
            'request' => $this->paidLeaveBusinessState($employee, $requestId),
            'cancellation_status' => PaidLeaveRequest::query()->findOrFail($requestId)->cancellation_status,
        ];
        $this->assertSame($cancellationState($returned, $returnedId), $cancellationState($rejected, $rejectedId));
        // 休暇は承認済みのまま残り、残数も変わらない。取消の申請は却下(最終)。
        $this->assertSame('approved', PaidLeaveRequest::query()->findOrFail($rejectedId)->status);
        $this->assertEqualsWithDelta(7.0, $this->paidLeaveRemainingOf($rejected), 0.0001);
        $this->assertSame('returned', PaidLeaveRequest::query()->findOrFail($rejectedId)->cancellation_status);
        $this->assertSame('rejected', WorkflowRequest::query()->findOrFail($rejectedCancellation)->status);
        $this->assertSame('returned', WorkflowRequest::query()->findOrFail($returnedCancellation)->status);
        // 取消の申請の印: 却下は cancellation.is_rejection=true、差戻しは false。
        $this->assertTrue($this->mineItem($rejected, '/api/paid-leave/requests/mine', $rejectedId)['cancellation']['is_rejection']);
        $this->assertFalse($this->mineItem($returned, '/api/paid-leave/requests/mine', $returnedId)['cancellation']['is_rejection']);
    }

    // ---- 特別休暇・代休の取消の申請 ----

    public function test_rejecting_a_special_leave_cancellation_request_marks_the_cancellation_as_rejection(): void
    {
        $type = $this->createSpecialLeaveType(['name' => '誕生日休暇', 'is_active' => true, 'requires_grant' => true]);
        $approvedRequest = function (User $employee) use ($type): string {
            $this->grantSpecialLeave(['user_id' => $employee->id, 'special_leave_type_id' => $type->id, 'granted_on' => '2025-07-01', 'expires_on' => '2027-06-30', 'granted_days' => 10]);
            foreach (['2026-08-10', '2026-08-11', '2026-08-12'] as $date) {
                $this->makeCompensatoryWorkingDayShift($employee, $this->leaveWorkStyle, $date);
            }
            $requestId = $this->actingAs($employee)->postJson('/api/special-leave/requests/workflow', [
                'special_leave_type_id' => $type->id, 'dates' => self::LEAVE_DATES, 'leave_type' => 'full', 'approver_user_id' => $this->approver->id,
            ])->assertCreated()->json('id');
            $this->approveRequest('special_leave', $requestId, $this->approver)->assertOk();

            return $requestId;
        };
        $requestCancellation = function (User $employee, string $requestId): string {
            $this->actingAs($employee)->postJson("/api/special-leave/requests/{$requestId}/cancellation-requests", [
                'approver_user_id' => $this->approver->id, 'reason' => '予定変更',
            ])->assertCreated();

            return (string) WorkflowRequest::query()->where('subject_type', 'special_leave_cancellation')->where('subject_id', $requestId)->value('id');
        };

        $returned = User::factory()->create();
        $returnedId = $approvedRequest($returned);
        $returnedCancellation = $requestCancellation($returned, $returnedId);
        $this->actingAs($this->approver)->postJson("/api/workflow-requests/{$returnedCancellation}/return", ['comment' => '見直し'])->assertOk();

        $rejected = User::factory()->create();
        $rejectedId = $approvedRequest($rejected);
        $rejectedCancellation = $requestCancellation($rejected, $rejectedId);
        $this->actingAs($this->approver)->postJson("/api/workflow-requests/{$rejectedCancellation}/reject", ['reason' => '今回は認められません'])
            ->assertOk()->assertJsonPath('status', 'rejected');

        $this->assertSame('approved', SpecialLeaveRequest::query()->findOrFail($rejectedId)->status);
        $this->assertSame('returned', SpecialLeaveRequest::query()->findOrFail($rejectedId)->cancellation_status);
        $this->assertTrue(SpecialLeaveRequest::query()->findOrFail($rejectedId)->cancellation_is_rejection);
        $this->assertFalse(SpecialLeaveRequest::query()->findOrFail($returnedId)->cancellation_is_rejection);
        $this->assertTrue($this->mineItem($rejected, '/api/special-leave/requests/mine', $rejectedId)['cancellation']['is_rejection']);
        $this->assertFalse($this->mineItem($returned, '/api/special-leave/requests/mine', $returnedId)['cancellation']['is_rejection']);
    }

    public function test_rejecting_a_compensatory_leave_cancellation_request_marks_the_cancellation_as_rejection(): void
    {
        $approvedRequest = function (User $employee): array {
            $grant = $this->holidayWorkGrantedAndConfirmed($employee);
            $requestId = $this->requestCompensatoryLeave($employee, $this->approver, '2026-09-10');
            $this->approveRequest('compensatory_leave', $requestId, $this->approver)->assertOk();

            return [$requestId, $grant];
        };
        $requestCancellation = function (User $employee, string $requestId): string {
            $this->actingAs($employee)->postJson("/api/compensatory-leave/requests/{$requestId}/cancellation-requests", [
                'approver_user_id' => $this->approver->id, 'reason' => '予定変更',
            ])->assertCreated();

            return (string) WorkflowRequest::query()->where('subject_type', 'compensatory_leave_cancellation')->where('subject_id', $requestId)->value('id');
        };

        $returned = User::factory()->create();
        [$returnedId] = $approvedRequest($returned);
        $returnedCancellation = $requestCancellation($returned, $returnedId);
        $this->actingAs($this->approver)->postJson("/api/workflow-requests/{$returnedCancellation}/return", ['comment' => '見直し'])->assertOk();

        $rejected = User::factory()->create();
        [$rejectedId] = $approvedRequest($rejected);
        $rejectedCancellation = $requestCancellation($rejected, $rejectedId);
        $this->actingAs($this->approver)->postJson("/api/workflow-requests/{$rejectedCancellation}/reject", ['reason' => '今回は認められません'])
            ->assertOk()->assertJsonPath('status', 'rejected');

        $this->assertTrue(CompensatoryLeaveRequest::query()->findOrFail($rejectedId)->cancellation_is_rejection);
        $this->assertFalse(CompensatoryLeaveRequest::query()->findOrFail($returnedId)->cancellation_is_rejection);
        $this->assertTrue($this->mineItem($rejected, '/api/compensatory-leave/requests/mine', $rejectedId)['cancellation']['is_rejection']);
        $this->assertFalse($this->mineItem($returned, '/api/compensatory-leave/requests/mine', $returnedId)['cancellation']['is_rejection']);
    }

    private function requestPaidCancellation(User $employee, string $requestId): string
    {
        $this->actingAs($employee)->postJson("/api/paid-leave/requests/{$requestId}/cancellation-requests", [
            'approver_user_id' => $this->approver->id, 'reason' => '予定変更',
        ])->assertCreated();

        return (string) WorkflowRequest::query()->where('subject_type', 'paid_leave_cancellation')->where('subject_id', $requestId)->value('id');
    }

    // ---- 月次勤怠 ----

    public function test_rejecting_a_monthly_attendance_submission_gives_the_same_result_as_returning_it(): void
    {
        $submit = function (User $employee): AttendanceMonth {
            $yearMonth = Carbon::today($employee->timezone)->format('Y-m');
            $this->actingAs($employee)->postJson('/api/attendance/clock-in')->assertSuccessful();
            $this->actingAs($employee)->postJson('/api/attendance/clock-out')->assertSuccessful();
            $this->actingAs($employee)->postJson("/api/attendance/months/{$yearMonth}/submit", ['approver_user_id' => $this->approver->id])
                ->assertSuccessful();

            return AttendanceMonth::query()->where('user_id', $employee->id)->where('year_month', $yearMonth)->firstOrFail();
        };

        $returned = User::factory()->create();
        $returnedMonth = $submit($returned);
        $this->returnRequest('attendance_month', $returnedMonth->id, $this->approver, '打刻を確認してください')->assertOk();

        $rejected = User::factory()->create();
        $rejectedMonth = $submit($rejected);
        $this->assertSame(AttendanceMonthStatus::SUBMITTED, $rejectedMonth->fresh()->status);
        $this->rejectRequest('attendance_month', $rejectedMonth->id, $this->approver)->assertOk()->assertJsonPath('status', 'rejected');

        // 業務側は差戻しと同じ: 月次勤怠は返されたまま(編集できる状態に戻る)。
        $this->assertSame(AttendanceMonthStatus::RETURNED, $rejectedMonth->fresh()->status);
        $this->assertSame($returnedMonth->fresh()->status, $rejectedMonth->fresh()->status);
        $this->assertSame('rejected', $this->workflowStatusOf('attendance_month', $rejectedMonth->id));
        // 業務側の印: 却下は is_rejection=true、差戻しは false(状態は返されたまま)。
        $this->assertTrue($rejectedMonth->fresh()->is_rejection);
        $this->assertFalse($returnedMonth->fresh()->is_rejection);
        $this->assertTrue($this->monthApi($rejected, $rejectedMonth->year_month)['is_rejection']);
        $this->assertFalse($this->monthApi($returned, $returnedMonth->year_month)['is_rejection']);
        // 返された月は、もう一度提出できる(差戻しと同じ)。
        $yearMonth = $rejectedMonth->year_month;
        $this->actingAs($rejected)->postJson("/api/attendance/months/{$yearMonth}/submit", ['approver_user_id' => $this->approver->id])
            ->assertSuccessful();
        // 再提出で印は戻る(差戻しと同じ状態になる)。
        $this->assertFalse($rejectedMonth->fresh()->is_rejection);
        $this->assertFalse($this->monthApi($rejected, $yearMonth)['is_rejection']);
    }

    // ---- 経費 ----

    public function test_rejecting_an_expense_claim_gives_the_same_result_as_returning_it(): void
    {
        $category = ExpenseCategory::query()->create([
            'code' => 'transportation', 'name' => '交通費',
            'evidence_type_default' => ExpenseCategory::EVIDENCE_FACT_REFERENCE_AVAILABLE,
            'approval_skip_threshold' => null,
        ]);
        $submit = function (User $employee) use ($category): string {
            $claimId = $this->actingAs($employee)->postJson('/api/expense-claims')->assertCreated()->json('id');
            $this->actingAs($employee)->postJson("/api/expense-claims/{$claimId}/items", [
                'category_id' => $category->id, 'description' => '電車', 'amount' => 500, 'usage_date' => '2026-07-01',
            ])->assertCreated();
            $this->actingAs($employee)->postJson("/api/expense-claims/{$claimId}/submit", ['approver_user_id' => $this->approver->id])
                ->assertOk()->assertJsonPath('status', 'in_review');

            return $claimId;
        };

        $returned = User::factory()->create();
        $returnedId = $submit($returned);
        $this->returnRequest('expense_claim', $returnedId, $this->approver, '領収書を確認してください')->assertOk();

        $rejected = User::factory()->create();
        $rejectedId = $submit($rejected);
        $this->rejectRequest('expense_claim', $rejectedId, $this->approver)->assertOk()->assertJsonPath('status', 'rejected');

        $this->assertSame(ExpenseClaimStatus::RETURNED, ExpenseClaim::query()->findOrFail($rejectedId)->status);
        $this->assertSame(ExpenseClaim::query()->findOrFail($returnedId)->status, ExpenseClaim::query()->findOrFail($rejectedId)->status);
        // 差戻しと同じく、業務のバックオフィスタスクは作られない。
        $this->assertSame(0, BackOfficeTask::query()->where('source_type', 'expense_claim')->where('source_id', $rejectedId)->count());
        $this->assertSame('rejected', $this->workflowStatusOf('expense_claim', $rejectedId));
        // 業務側の印と履歴: 却下は is_rejection=true・履歴は「却下」(rejected)。差戻しは false・履歴は returned。
        $this->assertTrue(ExpenseClaim::query()->findOrFail($rejectedId)->is_rejection);
        $this->assertFalse(ExpenseClaim::query()->findOrFail($returnedId)->is_rejection);
        $this->assertTrue($this->actingAs($rejected)->getJson("/api/expense-claims/{$rejectedId}")->assertOk()->json('is_rejection'));
        $this->assertFalse($this->actingAs($returned)->getJson("/api/expense-claims/{$returnedId}")->assertOk()->json('is_rejection'));
        $this->assertContains('rejected', $this->historyActions($rejected, $rejectedId));
        $this->assertNotContains('rejected', $this->historyActions($returned, $returnedId));
        $this->assertContains('returned', $this->historyActions($returned, $returnedId));
        // 承認・申請一覧の行バッジに使う要約にも印が出る。
        $this->assertTrue($this->actingAs($this->approver)->getJson('/api/workflow-requests/'.$this->workflowRequestIdFor('expense_claim', $rejectedId))
            ->assertOk()->json('subject_summary.is_rejection'));
        // 返された経費は、申請者が明細を直して提出し直せる(差戻しと同じ)。
        $this->actingAs($rejected)->postJson("/api/expense-claims/{$rejectedId}/items", [
            'category_id' => $category->id, 'description' => '追加', 'amount' => 300, 'usage_date' => '2026-07-02',
        ])->assertCreated();
        // 提出し直すと印は戻る。
        $this->actingAs($rejected)->postJson("/api/expense-claims/{$rejectedId}/submit", ['approver_user_id' => $this->approver->id])->assertOk();
        $this->assertFalse(ExpenseClaim::query()->findOrFail($rejectedId)->is_rejection);
    }

    // ---- 振替休日 ----

    public function test_rejecting_a_shift_swap_request_gives_the_same_result_as_returning_it(): void
    {
        $workStyle = $this->createSwapWorkStyle();
        $submit = function (User $employee) use ($workStyle): string {
            // 平日400分ずつ(週40時間に達すると振替できないため、既存の振替のテストと同じ量にする)。
            foreach (['2026-08-10', '2026-08-11', '2026-08-12', '2026-08-13', '2026-08-14'] as $date) {
                $this->assignSwapEntry($employee, $workStyle, $date, 'weekday', '09:00:00', '15:40:00');
            }
            $this->assignSwapEntry($employee, $workStyle, '2026-08-16', 'legal_holiday');

            return $this->actingAs($employee)->postJson('/api/shift-swap/requests/workflow', [
                'target_date' => '2026-08-16', 'substitute_date' => '2026-08-12', 'approver_user_id' => $this->approver->id,
            ])->assertCreated()->json('id');
        };

        $returned = User::factory()->create();
        $returnedId = $submit($returned);
        $this->returnRequest('shift_swap_request', $returnedId, $this->approver, '振替先を再検討してください')->assertOk();

        $rejected = User::factory()->create();
        $rejectedId = $submit($rejected);
        $this->rejectRequest('shift_swap_request', $rejectedId, $this->approver)->assertOk()->assertJsonPath('status', 'rejected');

        $this->assertSame(ShiftSwapRequestStatus::RETURNED, ShiftSwapRequest::query()->findOrFail($rejectedId)->status);
        $this->assertSame(
            ShiftSwapRequest::query()->findOrFail($returnedId)->status,
            ShiftSwapRequest::query()->findOrFail($rejectedId)->status,
        );
        $this->assertSame('rejected', $this->workflowStatusOf('shift_swap_request', $rejectedId));
        $this->assertTrue(ShiftSwapRequest::query()->findOrFail($rejectedId)->is_rejection);
        $this->assertFalse(ShiftSwapRequest::query()->findOrFail($returnedId)->is_rejection);
        $this->assertTrue($this->mineItem($rejected, '/api/shift-swap/requests/mine', $rejectedId)['is_rejection']);
        $this->assertFalse($this->mineItem($returned, '/api/shift-swap/requests/mine', $returnedId)['is_rejection']);
    }

    private function createSwapWorkStyle(): WorkStyle
    {
        $calendar = CompanyCalendar::query()->create(['name' => '2026年度-'.Str::random(6), 'week_starts_on' => 1]);
        $calendar->years()->create(['fiscal_year' => 2026, 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'status' => 'published']);

        return WorkStyle::query()->create([
            'code' => 'fixed-'.Str::random(8), 'name' => '固定勤務', 'work_time_system' => WorkStyle::WORK_TIME_SYSTEM_FIXED,
            'prescribed_daily_minutes' => 480, 'prescribed_weekly_minutes' => 2400,
            'default_start_time' => '09:00', 'default_end_time' => '18:00',
            'default_break_minutes' => 60, 'company_calendar_id' => $calendar->id, 'is_shift_based' => false,
            'legal_holiday_rule' => WorkStyle::LEGAL_HOLIDAY_RULE_WEEKLY,
        ]);
    }

    private function assignSwapEntry(User $employee, WorkStyle $workStyle, string $date, string $dayType, ?string $start = null, ?string $end = null): void
    {
        EmployeeCalendarEntryAggregate::retrieve((string) Str::uuid())->assign(
            userId: $employee->id, workDate: $date, workStyleId: $workStyle->id, shiftPatternId: null,
            dayType: $dayType, isWorkingDay: $dayType === 'weekday',
            isLegalHoliday: $dayType === 'legal_holiday', isCompanyHoliday: false,
            plannedStartAt: $start ? "{$date}T{$start}+09:00" : null, plannedEndAt: $end ? "{$date}T{$end}+09:00" : null,
            plannedBreakMinutes: 0, plannedBreakStartAt: null, plannedBreakEndAt: null,
            isPublished: true, isManuallyOverridden: false, assignedByUserId: $employee->id,
        )->persist();
    }
}
