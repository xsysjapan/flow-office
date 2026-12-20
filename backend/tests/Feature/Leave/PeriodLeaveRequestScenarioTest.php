<?php

namespace Tests\Feature\Leave;

use App\Domain\CompensatoryLeave\Commands\RequestCompensatoryLeave;
use App\Domain\CompensatoryLeaveAccount\Aggregates\CompensatoryLeaveAccountAggregate;
use App\Domain\EventSourcing\CommandBus;
use App\Domain\PaidLeave\Commands\RequestPaidLeave;
use App\Domain\PaidLeaveAccount\Aggregates\PaidLeaveAccountAggregate;
use App\Domain\PaidLeaveAccount\Commands\GrantPaidLeave;
use App\Domain\SpecialLeave\Commands\RequestSpecialLeave;
use App\Domain\SpecialLeaveAccount\Aggregates\SpecialLeaveAccountAggregate;
use App\Domain\Workflow\Commands\DraftWorkflowRequest;
use App\Models\AttendanceDay;
use App\Models\AttendanceDayLeave;
use App\Models\CompensatoryLeaveRequest;
use App\Models\LeaveAttendanceRateLeave;
use App\Models\PaidLeaveGrant;
use App\Models\PaidLeaveRequest;
use App\Models\PaidLeaveRequestDay;
use App\Models\PaidLeaveUsage;
use App\Models\SpecialLeaveRequest;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\WorkflowRequest;
use App\Models\WorkStyle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\CompensatoryLeave\CompensatoryLeaveTestHelpers;
use Tests\Feature\SpecialLeave\SpecialLeaveTestHelpers;
use Tests\Support\AssertsSingleTopLevelCommand;
use Tests\Support\DraftsLegacySiblingLeaveRequests;
use Tests\Support\ApprovesWorkflowRequests;
use Tests\TestCase;
use Tests\Support\CreatesSpecialLeaveTypes;
use Tests\Support\GrantsApprovalPermission;

/**
 * 期間・複数日の休暇を1つの申請にする(段階③b)の業務シナリオテスト(domain-testスキル。UI非依存、SQLite+Eloquent)。
 *
 * 1つの申請(ワークフローも1件)が、日ごとの消化記録・勤怠の休暇ビュー・出勤率の入力ビューに展開され、
 * どれか1日でも拒否されたら何も残らないこと、承認・取下げが全日に及ぶことを、ユースケースの操作から
 * 関係する全文脈の状態までを通して確かめる。有給を主に、特別休暇・代休は承認不要の直接の申請で確かめる。
 */
class PeriodLeaveRequestScenarioTest extends TestCase
{
    use GrantsApprovalPermission;
    use ApprovesWorkflowRequests;
    use CreatesSpecialLeaveTypes;

    use AssertsSingleTopLevelCommand;
    use CompensatoryLeaveTestHelpers;
    use DraftsLegacySiblingLeaveRequests;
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
        foreach (['2026-08-10', '2026-08-11', '2026-08-12', '2026-08-14'] as $date) {
            $this->makeCompensatoryWorkingDayShift($this->employee, $workStyle, $date);
        }
        app(CommandBus::class)->dispatch(new GrantPaidLeave($this->employee->id, '2025-07-01', '2027-06-30', 10.0, null));
    }

    // ---- 承認不要: 1回の操作で全日 ----

    public function test_a_period_request_without_approval_creates_one_request_and_expands_to_every_context_per_day(): void
    {
        $this->setApprovalRequired('paid', false);
        $bus = $this->recordCommands();

        $response = $this->actingAs($this->employee)->postJson('/api/paid-leave/requests', [
            'dates' => self::DATES, 'leave_type' => 'full', 'reason' => '夏休み',
        ])->assertCreated();

        $this->assertSingleTopLevelCommand($bus, RequestPaidLeave::class);
        $response->assertJsonPath('dates', self::DATES)->assertJsonPath('requested_days', 3)->assertJsonPath('target_date', '2026-08-10')->assertJsonPath('status', 'approved');
        $requestId = $response->json('id');

        // 休暇申請: 1件。日の子テーブルに3日。
        $this->assertSame(1, PaidLeaveRequest::query()->count());
        $this->assertSame(self::DATES, $this->requestDays($requestId));
        // 残数・使用: 日ごとの消化記録が3件、すべて確定。残数は10-3。
        $this->assertSame(3, PaidLeaveUsage::query()->where('paid_leave_request_id', $requestId)->where('is_cancelled', false)->where('is_confirmed', true)->count());
        $this->assertEqualsWithDelta(7.0, (float) PaidLeaveGrant::query()->where('user_id', $this->employee->id)->sum('remaining_days'), 0.0001);
        // 勤怠: 日ごとの休暇ビュー(承認済み)と勤怠日。
        $this->assertSame(self::DATES, AttendanceDayLeave::query()->where('leave_request_id', $requestId)->orderBy('work_date')->pluck('work_date')->map(fn ($d) => substr((string) $d, 0, 10))->all());
        $this->assertSame(3, AttendanceDayLeave::query()->where('leave_request_id', $requestId)->where('request_status', 'approved')->count());
        $this->assertSame(3, AttendanceDay::query()->where('user_id', $this->employee->id)->count());
        // 出勤率の入力: 日ごとの行(有効)。
        $this->assertSame(3, LeaveAttendanceRateLeave::query()->where('leave_request_id', $requestId)->where('request_status', 'approved')->count());
    }

    public function test_dates_that_are_not_consecutive_are_one_request(): void
    {
        $this->setApprovalRequired('paid', false);

        $response = $this->actingAs($this->employee)->postJson('/api/paid-leave/requests', [
            'dates' => ['2026-08-14', '2026-08-10'], 'leave_type' => 'full',
        ])->assertCreated();

        $response->assertJsonPath('dates', ['2026-08-10', '2026-08-14'])->assertJsonPath('requested_days', 2);
        $this->assertSame(1, PaidLeaveRequest::query()->count());
        $this->assertSame(2, PaidLeaveUsage::query()->where('is_cancelled', false)->count());
    }

    public function test_a_body_with_only_target_date_still_works_as_a_one_day_request(): void
    {
        $this->setApprovalRequired('paid', false);

        $response = $this->actingAs($this->employee)->postJson('/api/paid-leave/requests', [
            'target_date' => '2026-08-11', 'leave_type' => 'full',
        ])->assertCreated();

        $response->assertJsonPath('dates', ['2026-08-11'])->assertJsonPath('target_date', '2026-08-11')->assertJsonPath('requested_days', 1);
        $this->assertSame(['2026-08-11'], $this->requestDays($response->json('id')));
    }

    public function test_dates_win_over_target_date_when_both_are_sent(): void
    {
        $this->setApprovalRequired('paid', false);

        $response = $this->actingAs($this->employee)->postJson('/api/paid-leave/requests', [
            'dates' => ['2026-08-10', '2026-08-11'], 'target_date' => '2026-08-12', 'leave_type' => 'full',
        ])->assertCreated();

        $response->assertJsonPath('dates', ['2026-08-10', '2026-08-11']);
    }

    public function test_request_group_id_is_ignored_for_a_new_request(): void
    {
        $this->setApprovalRequired('paid', false);

        $this->actingAs($this->employee)->postJson('/api/paid-leave/requests', [
            'dates' => ['2026-08-10', '2026-08-11'], 'leave_type' => 'full', 'request_group_id' => (string) Str::uuid(),
        ])->assertCreated();

        $this->assertSame(1, PaidLeaveRequest::query()->count());
        $this->assertNull(PaidLeaveRequest::query()->first()->request_group_id);
    }

    public function test_the_my_requests_list_filters_by_any_day_of_the_period(): void
    {
        $this->setApprovalRequired('paid', false);
        $this->actingAs($this->employee)->postJson('/api/paid-leave/requests', ['dates' => self::DATES, 'leave_type' => 'full'])->assertCreated();

        $this->actingAs($this->employee)->getJson('/api/paid-leave/requests/mine?target_date=2026-08-11')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.dates', self::DATES);
        $this->actingAs($this->employee)->getJson('/api/paid-leave/requests/mine?target_date=2026-08-13')->assertOk()->assertJsonCount(0, 'data');
    }

    // ---- 拒否: どれか1日でも拒否されたら何も残らない ----

    public function test_a_day_without_a_work_schedule_rejects_the_whole_request_and_names_the_day(): void
    {
        $this->setApprovalRequired('paid', false);
        $before = $this->state();

        $this->actingAs($this->employee)->postJson('/api/paid-leave/requests', [
            'dates' => ['2026-08-10', '2026-08-13', '2026-08-11'], 'leave_type' => 'full',
        ])->assertStatus(422)->assertJsonPath('message', '2026-08-13は勤務予定日ではないため申請できません。');

        $this->assertSame($before, $this->state());
    }

    public function test_a_conflict_on_one_day_rejects_the_whole_request(): void
    {
        $this->setApprovalRequired('paid', false);
        $this->actingAs($this->employee)->postJson('/api/paid-leave/requests', ['dates' => ['2026-08-11'], 'leave_type' => 'full'])->assertCreated();
        $before = $this->state();

        $this->actingAs($this->employee)->postJson('/api/paid-leave/requests', ['dates' => self::DATES, 'leave_type' => 'full'])->assertStatus(422);

        $this->assertSame($before, $this->state());
    }

    public function test_a_closed_day_rejects_the_whole_request(): void
    {
        $this->setApprovalRequired('paid', false);
        $workStyle = WorkStyle::query()->firstOrFail();
        $this->makeCompensatoryWorkingDayShift($this->employee, $workStyle, '2026-07-31');
        $this->actingAs($this->employee)->postJson('/api/attendance/months/2026-07/submit', [
            'approver_user_id' => $this->approver->id,
        ])->assertSuccessful();
        $before = $this->state();

        $this->actingAs($this->employee)->postJson('/api/paid-leave/requests', [
            'dates' => ['2026-07-31', '2026-08-10'], 'leave_type' => 'full',
        ])->assertStatus(422);

        $this->assertSame($before, $this->state());
    }

    public function test_duplicate_dates_and_a_half_day_over_several_days_are_rejected(): void
    {
        $this->setApprovalRequired('paid', false);
        $before = $this->state();

        $this->actingAs($this->employee)->postJson('/api/paid-leave/requests', ['dates' => ['2026-08-10', '2026-08-10'], 'leave_type' => 'full'])->assertStatus(422);
        $this->actingAs($this->employee)->postJson('/api/paid-leave/requests', ['dates' => ['2026-08-10', '2026-08-11'], 'leave_type' => 'am_half'])->assertStatus(422);
        $this->actingAs($this->employee)->postJson('/api/paid-leave/requests', ['dates' => ['2026-08-10', '2026-08-11'], 'leave_type' => 'hourly', 'hours' => 2])->assertStatus(422);

        $this->assertSame($before, $this->state());
    }

    // ---- 承認が必要: 1件のワークフロー ----

    public function test_with_approval_one_workflow_covers_every_day_and_approval_confirms_all_usages(): void
    {
        $bus = $this->recordCommands();
        $response = $this->actingAs($this->employee)->postJson('/api/paid-leave/requests/workflow', [
            'dates' => self::DATES, 'leave_type' => 'full', 'approver_user_id' => $this->approver->id,
        ])->assertCreated();
        $this->assertSingleTopLevelCommand($bus, DraftWorkflowRequest::class);
        $requestId = $response->json('id');

        $this->assertSame(1, WorkflowRequest::query()->where('subject_type', 'paid_leave_request')->count());
        $workflow = WorkflowRequest::query()->where('subject_id', $requestId)->firstOrFail();
        $this->assertSame('submitted', $workflow->status);
        $this->assertSame(3, PaidLeaveUsage::query()->where('paid_leave_request_id', $requestId)->where('is_cancelled', false)->where('is_confirmed', false)->count());
        $this->assertSame(3, AttendanceDayLeave::query()->where('leave_request_id', $requestId)->where('request_status', 'submitted')->count());

        // 承認者の承認の詳細は、期間・日数を持つ。
        $this->actingAs($this->approver)->getJson("/api/workflow-requests/{$workflow->id}")->assertOk()
            ->assertJsonPath('subject_summary.dates', self::DATES)->assertJsonPath('subject_summary.requested_days', 3);

        $this->actingAs($this->approver)->postJson("/api/workflow-requests/{$workflow->id}/approve")->assertOk();

        $this->assertSame('approved', PaidLeaveRequest::query()->findOrFail($requestId)->status);
        $this->assertSame(3, PaidLeaveUsage::query()->where('paid_leave_request_id', $requestId)->where('is_confirmed', true)->count());
        $this->assertSame(3, AttendanceDayLeave::query()->where('leave_request_id', $requestId)->where('request_status', 'approved')->count());
        $this->assertSame(3, LeaveAttendanceRateLeave::query()->where('leave_request_id', $requestId)->where('request_status', 'approved')->count());
        $this->assertEqualsWithDelta(7.0, (float) PaidLeaveGrant::query()->where('user_id', $this->employee->id)->sum('remaining_days'), 0.0001);
        $this->assertSame(1, DB::table('stored_events')->where('aggregate_uuid', $requestId)->where('event_class', 'paid_leave_request.approved')->count());
    }

    public function test_withdrawing_the_workflow_cancels_every_day(): void
    {
        $requestId = $this->actingAs($this->employee)->postJson('/api/paid-leave/requests/workflow', [
            'dates' => self::DATES, 'leave_type' => 'full', 'approver_user_id' => $this->approver->id,
        ])->assertCreated()->json('id');
        $workflow = WorkflowRequest::query()->where('subject_id', $requestId)->firstOrFail();

        $this->actingAs($this->employee)->postJson("/api/workflow-requests/{$workflow->id}/cancel", ['reason' => '取りやめ'])->assertOk();

        $this->assertSame('cancelled', PaidLeaveRequest::query()->findOrFail($requestId)->status);
        $this->assertSame(0, PaidLeaveUsage::query()->where('paid_leave_request_id', $requestId)->where('is_cancelled', false)->count());
        $this->assertSame(3, AttendanceDayLeave::query()->where('leave_request_id', $requestId)->where('request_status', 'cancelled')->count());
        $this->assertSame(0, AttendanceDay::query()->where('user_id', $this->employee->id)->count());
        $this->assertEqualsWithDelta(10.0, (float) PaidLeaveGrant::query()->where('user_id', $this->employee->id)->sum('remaining_days'), 0.0001);
    }

    public function test_cancelling_an_approved_period_request_releases_every_day(): void
    {
        $this->setApprovalRequired('paid', false);
        $requestId = $this->actingAs($this->employee)->postJson('/api/paid-leave/requests', ['dates' => self::DATES, 'leave_type' => 'full'])->assertCreated()->json('id');

        $this->actingAs($this->employee)->postJson("/api/paid-leave/requests/{$requestId}/cancel")->assertOk();

        $this->assertSame(0, PaidLeaveUsage::query()->where('paid_leave_request_id', $requestId)->where('is_cancelled', false)->count());
        $this->assertSame(0, AttendanceDay::query()->where('user_id', $this->employee->id)->count());
        $this->assertEqualsWithDelta(10.0, (float) PaidLeaveGrant::query()->where('user_id', $this->employee->id)->sum('remaining_days'), 0.0001);
    }

    // ---- 勤怠の日の画面 ----

    public function test_the_attendance_day_response_lists_the_dates_of_the_request(): void
    {
        $this->setApprovalRequired('paid', false);
        $requestId = $this->actingAs($this->employee)->postJson('/api/paid-leave/requests', ['dates' => self::DATES, 'leave_type' => 'full'])->assertCreated()->json('id');
        $day = AttendanceDay::query()->where('user_id', $this->employee->id)->whereDate('work_date', '2026-08-11')->firstOrFail();

        $body = $this->actingAs($this->employee)->getJson("/api/attendance/days/{$day->id}")->assertOk()->json();
        $leaves = $body['data']['leaves'] ?? $body['leaves'];

        $this->assertSame($requestId, $leaves[0]['request_id']);
        $this->assertSame(self::DATES, $leaves[0]['request_dates']);
    }

    // ---- 既存の兄弟の申請は日ごとのまま ----

    public function test_existing_sibling_requests_stay_one_day_each_and_are_approved_together(): void
    {
        $groupId = (string) Str::uuid();
        $ids = [];
        foreach (self::DATES as $date) {
            $ids[] = $this->draftLegacySiblingLeaveRequest('paid', $this->employee->id, $this->approver->id, $date, $groupId);
        }

        $this->assertSame(3, PaidLeaveRequest::query()->count());
        foreach ($ids as $id) {
            $this->assertSame(1, PaidLeaveRequestDay::query()->where('request_id', $id)->count());
        }

        $this->approveRequest('paid_leave', $ids[0], $this->approver)->assertOk();

        $this->assertSame(3, PaidLeaveRequest::query()->where('status', 'approved')->count());
        $this->assertSame(3, PaidLeaveUsage::query()->where('is_confirmed', true)->count());
    }

    // ---- 特別休暇・代休(承認不要の直接の申請) ----

    public function test_a_special_leave_period_request_expands_per_day(): void
    {
        $type = $this->createSpecialLeaveType(['name' => '誕生日休暇', 'is_active' => true, 'requires_grant' => true]);
        $this->grantSpecialLeave(['user_id' => $this->employee->id, 'special_leave_type_id' => $type->id, 'granted_on' => '2025-07-01', 'expires_on' => '2027-06-30', 'granted_days' => 10]);
        SystemSetting::current()->update(['special_leave_requires_approval' => false]);

        $response = $this->actingAs($this->employee)->postJson('/api/special-leave/requests', [
            'special_leave_type_id' => $type->id, 'dates' => self::DATES, 'leave_type' => 'full',
        ])->assertCreated();
        $requestId = $response->json('id');

        $response->assertJsonPath('dates', self::DATES)->assertJsonPath('requested_days', 3);
        $this->assertSame(1, SpecialLeaveRequest::query()->count());
        $account = SpecialLeaveAccountAggregate::retrieve(SpecialLeaveAccountAggregate::streamIdFor($this->employee->id));
        $usageIds = $account->usageIdsForRequest($requestId);
        $this->assertCount(3, $usageIds);
        foreach ($usageIds as $usageId) {
            $this->assertSame('confirmed', $account->usageStatus($usageId));
        }
        $this->assertSame(3, AttendanceDayLeave::query()->where('leave_kind', 'special')->where('leave_request_id', $requestId)->count());

        $this->actingAs($this->employee)->postJson("/api/special-leave/requests/{$requestId}/cancel")->assertOk();
        $account = SpecialLeaveAccountAggregate::retrieve(SpecialLeaveAccountAggregate::streamIdFor($this->employee->id));
        foreach ($usageIds as $usageId) {
            $this->assertSame('cancelled', $account->usageStatus($usageId));
        }
    }

    public function test_a_compensatory_leave_period_request_expands_per_day(): void
    {
        // 代休の付与の確定で8月の月次が提出済みになるため、9月の日を申請する。
        $this->holidayWorkGrantedAndConfirmed($this->employee, ['2026-08-01', '2026-08-02', '2026-08-03']);
        $dates = ['2026-09-10', '2026-09-11', '2026-09-14'];
        foreach ($dates as $date) {
            $this->makeCompensatoryWorkingDayShift($this->employee, WorkStyle::query()->firstOrFail(), $date);
        }
        SystemSetting::current()->update(['compensatory_leave_requires_approval' => false]);

        $response = $this->actingAs($this->employee)->postJson('/api/compensatory-leave/requests', [
            'dates' => $dates, 'leave_type' => 'full',
        ])->assertCreated();
        $requestId = $response->json('id');

        $response->assertJsonPath('dates', $dates)->assertJsonPath('requested_days', 3);
        $this->assertSame(1, CompensatoryLeaveRequest::query()->count());
        $account = CompensatoryLeaveAccountAggregate::retrieve(CompensatoryLeaveAccountAggregate::streamIdFor($this->employee->id))->forUser($this->employee->id);
        $usageIds = $account->usageIdsForRequest($requestId);
        $this->assertCount(3, $usageIds);
        foreach ($usageIds as $usageId) {
            $this->assertSame('confirmed', $account->usageStatus($usageId));
        }
        $this->assertSame(3, AttendanceDayLeave::query()->where('leave_kind', 'compensatory')->where('leave_request_id', $requestId)->count());
    }

    public function test_the_usage_of_a_period_request_is_per_day_and_the_command_is_idempotent_per_day(): void
    {
        $this->setApprovalRequired('paid', false);
        $requestId = $this->actingAs($this->employee)->postJson('/api/paid-leave/requests', ['dates' => self::DATES, 'leave_type' => 'full'])->assertCreated()->json('id');
        $account = PaidLeaveAccountAggregate::retrieve(PaidLeaveAccountAggregate::streamIdFor($this->employee->id))->forUser($this->employee->id);

        $this->assertSame(
            array_map(fn (string $date) => \App\Domain\EventSourcing\Rebuild\LeaveUsageId::forDate('paid_leave', $requestId, $date), self::DATES),
            $account->usageIdsForRequest($requestId),
        );
    }

    // ---- ヘルパー ----

    private function setApprovalRequired(string $kind, bool $required): void
    {
        SystemSetting::current()->update([$kind.'_leave_requires_approval' => $required]);
    }

    /** @return list<string> */
    private function requestDays(string $requestId): array
    {
        return PaidLeaveRequestDay::query()->where('request_id', $requestId)->orderBy('work_date')->pluck('work_date')->map(fn ($d) => substr((string) $d, 0, 10))->all();
    }

    /** 休暇の申請に関わる全文脈の状態(拒否のときに何も変わらないことの比較用)。 */
    private function state(): array
    {
        return [
            'events' => DB::table('stored_events')->count(),
            'requests' => PaidLeaveRequest::query()->count(),
            'request_days' => PaidLeaveRequestDay::query()->count(),
            'usages' => PaidLeaveUsage::query()->count(),
            'leaves' => AttendanceDayLeave::query()->count(),
            'rate_leaves' => LeaveAttendanceRateLeave::query()->count(),
            'days' => AttendanceDay::query()->count(),
            'remaining' => (float) PaidLeaveGrant::query()->sum('remaining_days'),
        ];
    }
}
