<?php

namespace Tests\Feature\ShiftSwap;

use App\Domain\Attendance\Aggregates\EmployeeCalendarEntryAggregate;
use App\Domain\ShiftSwap\Projectors\ShiftSwapWorkflowLinkProjector;
use App\Models\CompanyCalendar;
use App\Models\EmployeeCalendarEntry;
use App\Models\ShiftSwapRequest;
use App\Models\ShiftSwapWorkflowLink;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\WorkflowRequest;
use App\Models\WorkStyle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ApprovesWorkflowRequests;
use Tests\TestCase;
use Tests\Support\GrantsApprovalPermission;

/**
 * 振替休日を申請する / 承認する。特別休暇(SpecialLeaveRequestTest)と同じ申請・承認の
 * 流れだが、ビジネスロジックは独立したApp\Domain\ShiftSwapとして実装されている。
 *
 * 対象週は常に月曜始まり(week_starts_on=1)の 2026-08-10(月)〜2026-08-16(日) を使う。
 */
class ShiftSwapRequestTest extends TestCase
{
    use GrantsApprovalPermission;
    use ApprovesWorkflowRequests;
    use RefreshDatabase;

    private function createWorkStyle(
        string $workTimeSystem = WorkStyle::WORK_TIME_SYSTEM_FIXED,
        string $legalHolidayRule = WorkStyle::LEGAL_HOLIDAY_RULE_WEEKLY,
    ): WorkStyle {
        $calendar = CompanyCalendar::query()->create(['name' => '2026年度-'.Str::random(6), 'week_starts_on' => 1]);
        $calendar->years()->create(['fiscal_year' => 2026, 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'status' => 'published']);

        return WorkStyle::query()->create([
            'code' => 'fixed-'.Str::random(8), 'name' => '固定勤務', 'work_time_system' => $workTimeSystem,
            'prescribed_daily_minutes' => 480, 'prescribed_weekly_minutes' => 2400,
            'default_start_time' => '09:00', 'default_end_time' => '18:00',
            'default_break_minutes' => 60, 'company_calendar_id' => $calendar->id, 'is_shift_based' => false,
            'legal_holiday_rule' => $legalHolidayRule,
        ]);
    }

    private function createWorkdayAssignment(User $user, WorkStyle $workStyle, string $date, int $minutes = 480): EmployeeCalendarEntry
    {
        $endTime = date('H:i:s', strtotime('09:00:00') + $minutes * 60);

        return $this->assignEntry($user, $workStyle, $date, 'weekday', '09:00:00', $endTime);
    }

    private function createLegalHolidayAssignment(User $user, WorkStyle $workStyle, string $date): EmployeeCalendarEntry
    {
        return $this->assignEntry($user, $workStyle, $date, 'legal_holiday');
    }

    private function createCompanyHolidayAssignment(User $user, WorkStyle $workStyle, string $date): EmployeeCalendarEntry
    {
        return $this->assignEntry($user, $workStyle, $date, 'company_holiday');
    }

    /** 勤務予定は割当イベントを記録し、Projectorに行を作らせる(ReadModelへ直接書かない)。 */
    private function assignEntry(User $user, WorkStyle $workStyle, string $date, string $dayType, ?string $start = null, ?string $end = null): EmployeeCalendarEntry
    {
        $id = (string) Str::uuid();
        EmployeeCalendarEntryAggregate::retrieve($id)->assign(
            userId: $user->id, workDate: $date, workStyleId: $workStyle->id, shiftPatternId: null,
            dayType: $dayType, isWorkingDay: $dayType === 'weekday',
            isLegalHoliday: $dayType === 'legal_holiday', isCompanyHoliday: $dayType === 'company_holiday',
            plannedStartAt: $start ? "{$date}T{$start}+09:00" : null, plannedEndAt: $end ? "{$date}T{$end}+09:00" : null,
            plannedBreakMinutes: 0, plannedBreakStartAt: null, plannedBreakEndAt: null,
            isPublished: true, isManuallyOverridden: false, assignedByUserId: $user->id,
        )->persist();

        return EmployeeCalendarEntry::query()->findOrFail($id);
    }

    /**
     * 平日(月〜金)を作成する。$minutesPerDayが480(週2400分)なら週40時間ちょうどに達する。
     */
    private function createWeekdays(User $user, WorkStyle $workStyle, int $minutesPerDay = 400): void
    {
        foreach (['2026-08-10', '2026-08-11', '2026-08-12', '2026-08-13', '2026-08-14'] as $date) {
            $this->createWorkdayAssignment($user, $workStyle, $date, $minutesPerDay);
        }
    }

    public function test_a_non_fixed_work_time_system_cannot_request_a_shift_swap(): void
    {
        $employee = User::factory()->create();
        $approver = $this->createApprover();
        $workStyle = $this->createWorkStyle(workTimeSystem: WorkStyle::WORK_TIME_SYSTEM_MONTHLY_VARIABLE);
        $this->createWeekdays($employee, $workStyle);
        $this->createLegalHolidayAssignment($employee, $workStyle, '2026-08-16');

        $response = $this->actingAs($employee)->postJson('/api/shift-swap/requests/workflow', [
            'target_date' => '2026-08-16',
            'substitute_date' => '2026-08-12',
            'approver_user_id' => $approver->id,
        ]);

        $response->assertStatus(422);
        $this->assertSame(0, ShiftSwapRequest::query()->count());
    }

    public function test_neither_date_being_a_holiday_is_rejected(): void
    {
        $employee = User::factory()->create();
        $approver = $this->createApprover();
        $workStyle = $this->createWorkStyle();
        $this->createWeekdays($employee, $workStyle);
        $this->createLegalHolidayAssignment($employee, $workStyle, '2026-08-16');

        $response = $this->actingAs($employee)->postJson('/api/shift-swap/requests/workflow', [
            'target_date' => '2026-08-10',
            'substitute_date' => '2026-08-17',
            'approver_user_id' => $approver->id,
        ]);

        $response->assertStatus(422);
    }

    public function test_both_dates_being_a_holiday_is_rejected(): void
    {
        $employee = User::factory()->create();
        $approver = $this->createApprover();
        $workStyle = $this->createWorkStyle();
        $this->createWeekdays($employee, $workStyle);
        $this->createLegalHolidayAssignment($employee, $workStyle, '2026-08-16');
        $this->createCompanyHolidayAssignment($employee, $workStyle, '2026-08-17');

        $response = $this->actingAs($employee)->postJson('/api/shift-swap/requests/workflow', [
            'target_date' => '2026-08-16',
            'substitute_date' => '2026-08-17',
            'approver_user_id' => $approver->id,
        ]);

        $response->assertStatus(422);
    }

    /**
     * target_dateを労働日、substitute_dateを休日にする(旧来と逆方向の)申請も許可される。
     * 週の制約・週40時間判定は、休日である側(substitute_date)を基準に行われる。
     */
    public function test_a_working_day_can_be_set_as_the_target_with_a_holiday_as_the_substitute(): void
    {
        $employee = User::factory()->create();
        $approver = $this->createApprover();
        $workStyle = $this->createWorkStyle();
        $this->createWeekdays($employee, $workStyle);
        $this->createLegalHolidayAssignment($employee, $workStyle, '2026-08-16');

        $requestId = $this->actingAs($employee)->postJson('/api/shift-swap/requests/workflow', [
            'target_date' => '2026-08-12',
            'substitute_date' => '2026-08-16',
            'approver_user_id' => $approver->id,
        ])->assertCreated()->json('id');

        $this->approveRequest('shift_swap_request', $requestId, $approver)->assertOk();
        $this->actingAs($employee)->getJson("/api/shift-swap/requests/{$requestId}")->assertOk()->assertJsonPath('status', 'approved');

        $target = EmployeeCalendarEntry::query()->where('user_id', $employee->id)->whereDate('work_date', '2026-08-12')->firstOrFail();
        $this->assertFalse((bool) $target->is_working_day);
        $this->assertTrue((bool) $target->is_legal_holiday);

        $substitute = EmployeeCalendarEntry::query()->where('user_id', $employee->id)->whereDate('work_date', '2026-08-16')->firstOrFail();
        $this->assertTrue((bool) $substitute->is_working_day);
        $this->assertFalse((bool) $substitute->is_legal_holiday);
    }

    public function test_a_legal_holiday_under_the_weekly_rule_cannot_be_swapped_to_a_different_week(): void
    {
        $employee = User::factory()->create();
        $approver = $this->createApprover();
        $workStyle = $this->createWorkStyle(legalHolidayRule: WorkStyle::LEGAL_HOLIDAY_RULE_WEEKLY);
        $this->createWeekdays($employee, $workStyle);
        $this->createLegalHolidayAssignment($employee, $workStyle, '2026-08-16');

        $response = $this->actingAs($employee)->postJson('/api/shift-swap/requests/workflow', [
            'target_date' => '2026-08-16',
            'substitute_date' => '2026-08-24', // 翌週の月曜日
            'approver_user_id' => $approver->id,
        ]);

        $response->assertStatus(422);
        $this->assertSame(0, ShiftSwapRequest::query()->count());
    }

    public function test_a_legal_holiday_under_the_weekly_rule_can_be_swapped_within_the_same_week(): void
    {
        $employee = User::factory()->create();
        $approver = $this->createApprover();
        $workStyle = $this->createWorkStyle(legalHolidayRule: WorkStyle::LEGAL_HOLIDAY_RULE_WEEKLY);
        $this->createWeekdays($employee, $workStyle);
        $this->createLegalHolidayAssignment($employee, $workStyle, '2026-08-16');

        $response = $this->actingAs($employee)->postJson('/api/shift-swap/requests/workflow', [
            'target_date' => '2026-08-16',
            'substitute_date' => '2026-08-12', // 同一週の水曜日
            'approver_user_id' => $approver->id,
        ]);

        $response->assertCreated();
        $response->assertJsonPath('status', 'submitted');
    }

    public function test_a_legal_holiday_under_the_four_weeks_four_days_rule_can_be_swapped_to_a_different_week(): void
    {
        $employee = User::factory()->create();
        $approver = $this->createApprover();
        $workStyle = $this->createWorkStyle(legalHolidayRule: WorkStyle::LEGAL_HOLIDAY_RULE_FOUR_WEEKS_FOUR_DAYS);
        $this->createWeekdays($employee, $workStyle);
        $this->createLegalHolidayAssignment($employee, $workStyle, '2026-08-16');

        $response = $this->actingAs($employee)->postJson('/api/shift-swap/requests/workflow', [
            'target_date' => '2026-08-16',
            'substitute_date' => '2026-08-24', // 翌週の月曜日
            'approver_user_id' => $approver->id,
        ]);

        $response->assertCreated();
    }

    public function test_a_request_is_rejected_when_the_target_weeks_planned_hours_already_reach_forty(): void
    {
        $employee = User::factory()->create();
        $approver = $this->createApprover();
        $workStyle = $this->createWorkStyle(legalHolidayRule: WorkStyle::LEGAL_HOLIDAY_RULE_WEEKLY);
        // 月〜金 480分 x 5日 = 2400分(週40時間ちょうど)
        $this->createWeekdays($employee, $workStyle, 480);
        $this->createLegalHolidayAssignment($employee, $workStyle, '2026-08-16');

        $response = $this->actingAs($employee)->postJson('/api/shift-swap/requests/workflow', [
            'target_date' => '2026-08-16',
            'substitute_date' => '2026-08-11', // 同一週の火曜日
            'approver_user_id' => $approver->id,
        ]);

        $response->assertStatus(422);
    }

    public function test_the_workflow_link_is_created_on_draft_and_replay_rebuilds_the_same_row(): void
    {
        $employee = User::factory()->create();
        $approver = $this->createApprover();
        $workStyle = $this->createWorkStyle(legalHolidayRule: WorkStyle::LEGAL_HOLIDAY_RULE_FOUR_WEEKS_FOUR_DAYS);
        $this->createWeekdays($employee, $workStyle);
        $this->createLegalHolidayAssignment($employee, $workStyle, '2026-08-16');

        $requestId = $this->actingAs($employee)->postJson('/api/shift-swap/requests/workflow', [
            'target_date' => '2026-08-16',
            'substitute_date' => '2026-08-24',
            'approver_user_id' => $approver->id,
            'reason' => '私用のため',
        ])->assertCreated()->json('id');

        // レスポンスのidは振替休日申請のID。ワークフローのIDは申請の subject_id で引く。
        $shiftSwapRequestId = $requestId;
        $workflowRequestId = WorkflowRequest::query()->where('subject_id', $shiftSwapRequestId)->value('id');
        $this->assertDatabaseHas('shift_swap_workflow_links', [
            'workflow_request_id' => $workflowRequestId,
            'shift_swap_request_id' => $shiftSwapRequestId,
        ]);

        $before = ShiftSwapWorkflowLink::query()->orderBy('workflow_request_id')
            ->get(['workflow_request_id', 'shift_swap_request_id'])->map->getAttributes()->values()->all();

        DB::table('shift_swap_workflow_links')->delete();
        Artisan::call('event-sourcing:replay', ['projector' => [ShiftSwapWorkflowLinkProjector::class], '--force' => true]);

        $after = ShiftSwapWorkflowLink::query()->orderBy('workflow_request_id')
            ->get(['workflow_request_id', 'shift_swap_request_id'])->map->getAttributes()->values()->all();
        $this->assertSame($before, $after);
    }

    public function test_approving_swaps_the_target_and_substitute_shift_fields(): void
    {
        $employee = User::factory()->create();
        $approver = $this->createApprover();
        $workStyle = $this->createWorkStyle(legalHolidayRule: WorkStyle::LEGAL_HOLIDAY_RULE_FOUR_WEEKS_FOUR_DAYS);
        $this->createWeekdays($employee, $workStyle);
        $this->createLegalHolidayAssignment($employee, $workStyle, '2026-08-16');
        // 振替先(2026-08-24)はまだ勤務予定行が展開されていない。

        $requestId = $this->actingAs($employee)->postJson('/api/shift-swap/requests/workflow', [
            'target_date' => '2026-08-16',
            'substitute_date' => '2026-08-24',
            'approver_user_id' => $approver->id,
            'reason' => '私用のため',
        ])->assertCreated()->json('id');

        $this->approveRequest('shift_swap_request', $requestId, $approver)->assertOk();
        $this->actingAs($employee)->getJson("/api/shift-swap/requests/{$requestId}")->assertOk()->assertJsonPath('status', 'approved');

        $target = EmployeeCalendarEntry::query()->where('user_id', $employee->id)->whereDate('work_date', '2026-08-16')->firstOrFail();
        $this->assertTrue((bool) $target->is_working_day);
        $this->assertFalse((bool) $target->is_legal_holiday);
        $this->assertFalse((bool) $target->is_company_holiday);
        $this->assertSame('2026-08-16 09:00:00', $target->planned_start_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-08-16 18:00:00', $target->planned_end_at->format('Y-m-d H:i:s'));
        $this->assertTrue((bool) $target->is_manually_overridden);

        $substitute = EmployeeCalendarEntry::query()->where('user_id', $employee->id)->whereDate('work_date', '2026-08-24')->firstOrFail();
        $this->assertFalse((bool) $substitute->is_working_day);
        $this->assertTrue((bool) $substitute->is_legal_holiday);
        $this->assertFalse((bool) $substitute->is_company_holiday);
        $this->assertNull($substitute->planned_start_at);
        $this->assertTrue((bool) $substitute->is_manually_overridden);
    }

    public function test_only_the_designated_approver_can_approve(): void
    {
        $employee = User::factory()->create();
        $approver = $this->createApprover();
        $other = User::factory()->create();
        $workStyle = $this->createWorkStyle(legalHolidayRule: WorkStyle::LEGAL_HOLIDAY_RULE_WEEKLY);
        $this->createWeekdays($employee, $workStyle);
        $this->createLegalHolidayAssignment($employee, $workStyle, '2026-08-16');

        $requestId = $this->actingAs($employee)->postJson('/api/shift-swap/requests/workflow', [
            'target_date' => '2026-08-16',
            'substitute_date' => '2026-08-12',
            'approver_user_id' => $approver->id,
        ])->assertCreated()->json('id');

        $this->approveRequest('shift_swap_request', $requestId, $other)->assertStatus(422);
        $this->assertSame('submitted', ShiftSwapRequest::query()->findOrFail($requestId)->status);
    }

    public function test_approver_can_return_a_request_with_a_comment(): void
    {
        $employee = User::factory()->create();
        $approver = $this->createApprover();
        $workStyle = $this->createWorkStyle(legalHolidayRule: WorkStyle::LEGAL_HOLIDAY_RULE_WEEKLY);
        $this->createWeekdays($employee, $workStyle);
        $this->createLegalHolidayAssignment($employee, $workStyle, '2026-08-16');

        $requestId = $this->actingAs($employee)->postJson('/api/shift-swap/requests/workflow', [
            'target_date' => '2026-08-16',
            'substitute_date' => '2026-08-12',
            'approver_user_id' => $approver->id,
        ])->assertCreated()->json('id');

        $this->returnRequest('shift_swap_request', $requestId, $approver, '振替先を再検討してください')->assertOk();
        $this->actingAs($employee)->getJson("/api/shift-swap/requests/{$requestId}")->assertOk()->assertJsonPath('status', 'returned');

        $this->assertSame('振替先を再検討してください', ShiftSwapRequest::query()->findOrFail($requestId)->return_comment);
    }

    public function test_employee_can_cancel_their_own_submitted_request(): void
    {
        $employee = User::factory()->create();
        $approver = $this->createApprover();
        $workStyle = $this->createWorkStyle(legalHolidayRule: WorkStyle::LEGAL_HOLIDAY_RULE_WEEKLY);
        $this->createWeekdays($employee, $workStyle);
        $this->createLegalHolidayAssignment($employee, $workStyle, '2026-08-16');

        $requestId = $this->actingAs($employee)->postJson('/api/shift-swap/requests/workflow', [
            'target_date' => '2026-08-16',
            'substitute_date' => '2026-08-12',
            'approver_user_id' => $approver->id,
        ])->assertCreated()->json('id');

        $response = $this->actingAs($employee)->postJson("/api/shift-swap/requests/{$requestId}/cancel");
        $response->assertOk();
        $response->assertJsonPath('status', 'cancelled');

        $workflowRequest = WorkflowRequest::query()->where('subject_id', $requestId)->firstOrFail();
        $this->assertSame('cancelled', $workflowRequest->status);
    }

    /**
     * system_settings.shift_swap_requires_approval=falseの場合、承認ワークフローを経由せず
     * 申請と同時に自動承認・シフト入れ替えまで完結する。
     */
    public function test_when_approval_is_not_required_the_request_is_auto_approved_and_swaps_the_shift(): void
    {
        SystemSetting::current()->update(['shift_swap_requires_approval' => false]);

        $employee = User::factory()->create();
        $workStyle = $this->createWorkStyle(legalHolidayRule: WorkStyle::LEGAL_HOLIDAY_RULE_WEEKLY);
        $this->createWeekdays($employee, $workStyle);
        $this->createLegalHolidayAssignment($employee, $workStyle, '2026-08-16');

        $response = $this->actingAs($employee)->postJson('/api/shift-swap/requests', [
            'target_date' => '2026-08-16',
            'substitute_date' => '2026-08-12',
        ]);

        $response->assertCreated();
        $response->assertJsonPath('status', 'approved');
        $requestId = $response->json('id');

        $this->assertSame(0, WorkflowRequest::query()->where('subject_id', $requestId)->count());

        $target = EmployeeCalendarEntry::query()->where('user_id', $employee->id)->whereDate('work_date', '2026-08-16')->firstOrFail();
        $this->assertTrue((bool) $target->is_working_day);

        $substitute = EmployeeCalendarEntry::query()->where('user_id', $employee->id)->whereDate('work_date', '2026-08-12')->firstOrFail();
        $this->assertFalse((bool) $substitute->is_working_day);
        $this->assertTrue((bool) $substitute->is_legal_holiday);
    }

    /**
     * 所定休日(法定休日ではない)も振替対象にでき、法定休日の同一週制約は適用されない。
     */
    public function test_a_company_holiday_can_be_swapped_to_a_different_week(): void
    {
        $employee = User::factory()->create();
        $approver = $this->createApprover();
        $workStyle = $this->createWorkStyle(legalHolidayRule: WorkStyle::LEGAL_HOLIDAY_RULE_WEEKLY);
        $this->createWeekdays($employee, $workStyle);
        $this->createCompanyHolidayAssignment($employee, $workStyle, '2026-08-15');

        $response = $this->actingAs($employee)->postJson('/api/shift-swap/requests/workflow', [
            'target_date' => '2026-08-15',
            'substitute_date' => '2026-08-24', // 翌週の月曜日
            'approver_user_id' => $approver->id,
        ]);

        $response->assertCreated();
    }

    public function test_my_requests_and_workflow_to_approve_list_the_correct_requests(): void
    {
        $employee = User::factory()->create();
        $approver = $this->createApprover();
        $workStyle = $this->createWorkStyle(legalHolidayRule: WorkStyle::LEGAL_HOLIDAY_RULE_WEEKLY);
        $this->createWeekdays($employee, $workStyle);
        $this->createLegalHolidayAssignment($employee, $workStyle, '2026-08-16');

        $this->actingAs($employee)->postJson('/api/shift-swap/requests/workflow', [
            'target_date' => '2026-08-16',
            'substitute_date' => '2026-08-12',
            'approver_user_id' => $approver->id,
        ])->assertCreated();

        $this->actingAs($employee)->getJson('/api/shift-swap/requests/mine')->assertOk()->assertJsonCount(1);
        $this->actingAs($approver)->getJson('/api/workflow-requests/to-approve')->assertOk()->assertJsonCount(1, 'data');
    }

    /** 差戻しは終わり: 同じワークフローの提出・取消はできず、「申請し直す」で新しいワークフロー(元への参照・差戻しの理由)を作る。 */
    public function test_returned_request_is_final_and_resubmitting_creates_a_new_workflow(): void
    {
        $employee = User::factory()->create();
        $approver = $this->createApprover();
        $workStyle = $this->createWorkStyle(legalHolidayRule: WorkStyle::LEGAL_HOLIDAY_RULE_WEEKLY);
        $this->createWeekdays($employee, $workStyle);
        $this->createLegalHolidayAssignment($employee, $workStyle, '2026-08-16');
        $payload = ['target_date' => '2026-08-16', 'substitute_date' => '2026-08-12', 'approver_user_id' => $approver->id];

        $requestId = $this->actingAs($employee)->postJson('/api/shift-swap/requests/workflow', $payload)->assertCreated()->json('id');
        $workflowId = \App\Models\WorkflowRequest::query()->where('subject_id', $requestId)->value('id');
        $this->returnRequest('shift_swap_request', $requestId, $approver, '振替先を再検討してください')->assertOk();

        $this->actingAs($employee)->postJson("/api/workflow-requests/{$workflowId}/submit")->assertStatus(422);
        $this->actingAs($employee)->postJson("/api/workflow-requests/{$workflowId}/cancel", ['reason' => 'やめる'])->assertStatus(422);
        $this->assertSame('returned', ShiftSwapRequest::query()->findOrFail($requestId)->status);

        $newRequestId = $this->actingAs($employee)->postJson('/api/shift-swap/requests/workflow', $payload + ['resubmission_of' => $workflowId])
            ->assertCreated()->json('id');
        $newWorkflow = \App\Models\WorkflowRequest::query()->where('subject_id', $newRequestId)->firstOrFail();

        $this->assertNotSame($workflowId, $newWorkflow->id);
        $this->assertSame($workflowId, $newWorkflow->resubmission_of);
        $this->assertSame('submitted', $newWorkflow->status);
        $this->assertSame('returned', ShiftSwapRequest::query()->findOrFail($requestId)->status);
        $this->actingAs($approver)->getJson("/api/workflow-requests/{$newWorkflow->id}")
            ->assertOk()->assertJsonPath('resubmission_returned.comment', '振替先を再検討してください');
    }

    public function test_workflow_show_returns_the_shift_swap_subject_for_resubmission(): void
    {
        $employee = User::factory()->create();
        $approver = $this->createApprover();
        $workStyle = $this->createWorkStyle(legalHolidayRule: WorkStyle::LEGAL_HOLIDAY_RULE_FOUR_WEEKS_FOUR_DAYS);
        $this->createWeekdays($employee, $workStyle);
        $this->createLegalHolidayAssignment($employee, $workStyle, '2026-08-16');

        $swapId = $this->actingAs($employee)->postJson('/api/shift-swap/requests/workflow', [
            'target_date' => '2026-08-16',
            'substitute_date' => '2026-08-24',
            'approver_user_id' => $approver->id,
            'reason' => '私用のため',
        ])->assertCreated()->json('id');
        $workflowId = WorkflowRequest::query()->where('subject_id', $swapId)->value('id');

        $this->actingAs($approver)->postJson("/api/workflow-requests/{$workflowId}/return", ['comment' => '再検討'])->assertOk();

        $this->actingAs($employee)->getJson("/api/workflow-requests/{$workflowId}")
            ->assertOk()
            ->assertJsonPath('subject_type', 'shift_swap_request')
            ->assertJsonPath('subject.type', 'shift_swap_request')
            ->assertJsonPath('subject.id', $swapId)
            ->assertJsonPath('subject.target_date', '2026-08-16')
            ->assertJsonPath('subject.substitute_date', '2026-08-24')
            ->assertJsonPath('subject.reason', '私用のため');
    }
}
