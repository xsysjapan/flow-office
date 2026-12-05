<?php

namespace Tests\Feature\Attendance;

use App\Models\AttendanceDay;
use App\Models\AttendanceMonth;
use App\Models\CompanyCalendar;
use App\Models\EmployeeCalendarEntry;
use App\Models\Role;
use App\Models\User;
use App\Models\WorkflowRequest;
use App\Models\WorkStyle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Spatie\EventSourcing\StoredEvents\Models\EloquentStoredEvent;
use Tests\Support\GrantsApprovalPermission;
use Tests\TestCase;

/**
 * UC-A001〜UC-A011: 打刻から月次締めまでの一連の流れ。
 */
class AttendanceFlowTest extends TestCase
{
    use GrantsApprovalPermission;
    use RefreshDatabase;

    public function test_clock_in_break_and_clock_out_calculates_overtime_and_late_night(): void
    {
        $employee = User::factory()->create();
        $today = Carbon::today($employee->timezone);

        $calendar = CompanyCalendar::query()->create(['name' => '2026年度', 'week_starts_on' => 1]);
        $calendar->years()->create(['fiscal_year' => 2026, 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'status' => 'published']);
        $workStyle = WorkStyle::query()->create([
            'code' => 'standard', 'name' => '通常勤務', 'work_time_system' => 'fixed',
            'prescribed_daily_minutes' => 480, 'prescribed_weekly_minutes' => 2400,
            'default_start_time' => '09:00', 'default_end_time' => '18:00',
            'default_break_minutes' => 60, 'company_calendar_id' => $calendar->id, 'is_shift_based' => false,
        ]);
        EmployeeCalendarEntry::query()->create([
            'user_id' => $employee->id, 'work_date' => $today->toDateString(), 'work_style_id' => $workStyle->id,
            'day_type' => 'weekday', 'is_working_day' => true, 'is_legal_holiday' => false, 'is_company_holiday' => false,
            'planned_start_at' => $today->copy()->setTime(9, 0), 'planned_end_at' => $today->copy()->setTime(18, 0),
            'planned_break_minutes' => 60,
        ]);

        $this->actingAs($employee)->postJson('/api/attendance/clock-in')->assertSuccessful()->assertJsonPath('status', 'working');
        $this->actingAs($employee)->postJson('/api/attendance/break/start')->assertOk()->assertJsonPath('status', 'on_break');
        $this->actingAs($employee)->postJson('/api/attendance/break/end')->assertOk()->assertJsonPath('status', 'working');

        $dayId = $this->actingAs($employee)->getJson('/api/attendance/today')->json('id');

        // 社員のタイムゾーン(既定値 Asia/Tokyo)での壁時計時刻を、オフセット付きISO8601で送る
        // (docs/06-usecases-auth.md UC-003: APIの日時は必ずオフセット付きで送受信する)。
        $dateString = $today->toDateString();
        $editResponse = $this->actingAs($employee)->putJson("/api/attendance/days/{$dayId}", [
            'actual_start_at' => "{$dateString}T09:00:00+09:00",
            'actual_end_at' => "{$dateString}T23:00:00+09:00",
            'breaks' => [[
                'start' => "{$dateString}T12:00:00+09:00",
                'end' => "{$dateString}T13:00:00+09:00",
            ]],
            'reason' => 'テスト調整',
        ]);

        $editResponse->assertOk();
        $calculation = $editResponse->json('calculation');
        $this->assertSame(780, $calculation['work_minutes']);
        $this->assertSame(300, $calculation['statutory_excess_overtime_minutes']);
        $this->assertSame(60, $calculation['late_night_work_minutes']);
        // 22:00〜23:00の深夜1時間は、法定外残業の時間帯(18:00〜23:00)に完全に含まれる。
        $this->assertSame(60, $calculation['late_night_statutory_excess_overtime_minutes']);
        $this->assertSame(0, $calculation['late_night_prescribed_work_minutes']);
        $this->assertSame(0, $calculation['late_night_statutory_within_overtime_minutes']);
    }

    /**
     * 所定労働時間(6時間)より長く法定8時間以内で働いた場合、深夜時間帯が「法定内残業」の
     * 時間帯に完全に含まれるケース。所定労働・法定外残業の深夜はいずれも発生しない。
     */
    public function test_late_night_overlapping_non_statutory_overtime_is_recorded_separately(): void
    {
        $employee = User::factory()->create();
        $today = Carbon::today($employee->timezone);
        $dateString = $today->toDateString();
        $nextDateString = $today->copy()->addDay()->toDateString();

        $calendar = CompanyCalendar::query()->create(['name' => '2026年度', 'week_starts_on' => 1]);
        $calendar->years()->create(['fiscal_year' => 2026, 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'status' => 'published']);
        $workStyle = WorkStyle::query()->create([
            'code' => 'part-time', 'name' => '時短勤務', 'work_time_system' => 'fixed',
            'prescribed_daily_minutes' => 360, 'prescribed_weekly_minutes' => 1800,
            'default_start_time' => '16:00', 'default_end_time' => '22:00',
            'default_break_minutes' => 0, 'company_calendar_id' => $calendar->id, 'is_shift_based' => false,
        ]);
        EmployeeCalendarEntry::query()->create([
            'user_id' => $employee->id, 'work_date' => $dateString, 'work_style_id' => $workStyle->id,
            'day_type' => 'weekday', 'is_working_day' => true, 'is_legal_holiday' => false, 'is_company_holiday' => false,
            'planned_start_at' => $today->copy()->setTime(16, 0), 'planned_end_at' => $today->copy()->setTime(22, 0),
            'planned_break_minutes' => 0,
        ]);

        $this->actingAs($employee)->postJson('/api/attendance/clock-in')->assertSuccessful();
        $dayId = $this->actingAs($employee)->getJson('/api/attendance/today')->json('id');

        // 16:00〜24:00(休憩なし)で労働時間8時間。所定(6時間)は超えるが法定8時間は超えない。
        $editResponse = $this->actingAs($employee)->putJson("/api/attendance/days/{$dayId}", [
            'actual_start_at' => "{$dateString}T16:00:00+09:00",
            'actual_end_at' => "{$nextDateString}T00:00:00+09:00",
            'breaks' => [],
            'reason' => 'テスト調整',
        ]);

        $editResponse->assertOk();
        $calculation = $editResponse->json('calculation');
        $this->assertSame(480, $calculation['work_minutes']);
        $this->assertSame(120, $calculation['statutory_within_overtime_minutes'], '所定6時間を超え法定8時間以内の2時間');
        $this->assertSame(0, $calculation['statutory_excess_overtime_minutes']);
        $this->assertSame(120, $calculation['late_night_work_minutes'], '22:00〜24:00の2時間');
        $this->assertSame(0, $calculation['late_night_prescribed_work_minutes'], '所定労働(16:00〜22:00)は深夜帯にかからない');
        $this->assertSame(120, $calculation['late_night_statutory_within_overtime_minutes'], '法定内残業(22:00〜24:00)がそのまま深夜と重なる');
        $this->assertSame(0, $calculation['late_night_statutory_excess_overtime_minutes']);
    }

    /**
     * 海外出張中は、現地時刻(=deep-night判定に使う時刻)が社員本人の既定タイムゾーンと
     * 異なる。編集時に送ったオフセットのまま記録・表示され、深夜時間の判定もその現地時刻を
     * 基準に行われることを確認する (docs/03-architecture.md 3.4)。
     */
    public function test_editing_a_day_with_a_business_trip_offset_preserves_that_offset_and_calculates_late_night_locally(): void
    {
        $employee = User::factory()->create(); // timezone: Asia/Tokyo (既定値)

        $this->actingAs($employee)->postJson('/api/attendance/clock-in')->assertSuccessful();
        $dayId = $this->actingAs($employee)->getJson('/api/attendance/today')->json('id');
        $today = Carbon::today($employee->timezone);
        $previousDay = $today->copy()->subDay()->toDateString();
        $today = $today->toDateString();

        // ニューヨーク出張中(-05:00)、現地22:00〜翌05:00の勤務。
        $editResponse = $this->actingAs($employee)->putJson("/api/attendance/days/{$dayId}", [
            'actual_start_at' => "{$previousDay}T22:00:00-05:00",
            'actual_end_at' => "{$today}T05:00:00-05:00",
            'breaks' => [],
            'reason' => '出張のため現地時刻で記録',
        ]);

        $editResponse->assertOk();
        $editResponse->assertJsonPath('actual_start_at', "{$previousDay}T22:00:00-05:00");
        $editResponse->assertJsonPath('actual_end_at', "{$today}T05:00:00-05:00");
        $editResponse->assertJsonPath('utc_offset_minutes', -300);

        $calculation = $editResponse->json('calculation');
        $this->assertSame(420, $calculation['work_minutes']);
        $this->assertSame(420, $calculation['late_night_work_minutes']);
        // 所定労働時間が無く労働時間420分は日8時間(480分)以内のため、法定外残業は発生しない。
        $this->assertSame(0, $calculation['statutory_excess_overtime_minutes']);
        $this->assertSame(0, $calculation['late_night_statutory_excess_overtime_minutes']);
    }

    public function test_editing_a_clocked_out_day_to_clear_both_actuals_makes_it_not_started(): void
    {
        $employee = User::factory()->create();

        $this->actingAs($employee)->postJson('/api/attendance/clock-in')->assertSuccessful();
        $dayId = $this->actingAs($employee)->getJson('/api/attendance/today')->json('id');
        $dateString = Carbon::today($employee->timezone)->toDateString();

        $this->actingAs($employee)->putJson("/api/attendance/days/{$dayId}", [
            'actual_start_at' => "{$dateString}T09:00:00+09:00",
            'actual_end_at' => "{$dateString}T18:00:00+09:00",
            'breaks' => [],
            'reason' => '実績を入力',
        ])->assertOk();
        $this->assertSame('clocked_out', AttendanceDay::query()->findOrFail($dayId)->status);

        $this->actingAs($employee)->putJson("/api/attendance/days/{$dayId}", [
            'actual_start_at' => null,
            'actual_end_at' => null,
            'breaks' => [],
            'reason' => '実績を消す',
        ])->assertOk();
        $this->assertSame('not_started', AttendanceDay::query()->findOrFail($dayId)->status);
    }

    public function test_editing_a_day_with_mismatched_offsets_across_fields_is_rejected(): void
    {
        $employee = User::factory()->create();

        $this->actingAs($employee)->postJson('/api/attendance/clock-in')->assertSuccessful();
        $dayId = $this->actingAs($employee)->getJson('/api/attendance/today')->json('id');
        $today = Carbon::today($employee->timezone);
        $previousDay = $today->copy()->subDay()->toDateString();
        $today = $today->toDateString();

        $editResponse = $this->actingAs($employee)->putJson("/api/attendance/days/{$dayId}", [
            'actual_start_at' => "{$previousDay}T22:00:00-05:00",
            'actual_end_at' => "{$today}T05:00:00+09:00",
            'breaks' => [],
            'reason' => 'オフセット不一致テスト',
        ]);

        $editResponse->assertStatus(422);
    }

    public function test_editing_a_day_with_actual_end_before_actual_start_is_rejected(): void
    {
        $employee = User::factory()->create();

        $this->actingAs($employee)->postJson('/api/attendance/clock-in')->assertSuccessful();
        $dayId = $this->actingAs($employee)->getJson('/api/attendance/today')->json('id');
        $today = Carbon::today($employee->timezone)->toDateString();

        $this->actingAs($employee)->putJson("/api/attendance/days/{$dayId}", [
            'actual_start_at' => "{$today}T18:00:00+09:00",
            'actual_end_at' => "{$today}T09:00:00+09:00",
            'breaks' => [],
            'reason' => '退勤が出勤より前(拒否されるべき)',
        ])->assertStatus(422);
    }

    public function test_editing_a_day_with_a_break_outside_actual_times_is_rejected(): void
    {
        $employee = User::factory()->create();

        $this->actingAs($employee)->postJson('/api/attendance/clock-in')->assertSuccessful();
        $dayId = $this->actingAs($employee)->getJson('/api/attendance/today')->json('id');
        $today = Carbon::today($employee->timezone)->toDateString();

        $this->actingAs($employee)->putJson("/api/attendance/days/{$dayId}", [
            'actual_start_at' => "{$today}T09:00:00+09:00",
            'actual_end_at' => "{$today}T18:00:00+09:00",
            'breaks' => [['start' => "{$today}T18:30:00+09:00", 'end' => "{$today}T19:00:00+09:00"]],
            'reason' => '退勤後の休憩(拒否されるべき)',
        ])->assertStatus(422);
    }

    public function test_editing_a_day_with_actual_times_more_than_one_day_from_the_work_date_is_rejected(): void
    {
        $employee = User::factory()->create();

        $this->actingAs($employee)->postJson('/api/attendance/clock-in')->assertSuccessful();
        $dayId = $this->actingAs($employee)->getJson('/api/attendance/today')->json('id');
        $today = Carbon::today($employee->timezone);

        $this->actingAs($employee)->putJson("/api/attendance/days/{$dayId}", [
            'actual_start_at' => $today->copy()->subDays(2)->toDateString().'T09:00:00+09:00',
            'actual_end_at' => $today->toDateString().'T18:00:00+09:00',
            'breaks' => [],
            'reason' => '勤務日から2日離れた出勤時刻(拒否されるべき)',
        ])->assertStatus(422);
    }

    public function test_month_submit_approve_close_locks_days(): void
    {
        $employee = User::factory()->create();
        $approver = User::factory()->create();
        $admin = User::factory()->create();
        $today = Carbon::today($employee->timezone);

        $this->actingAs($employee)->postJson('/api/attendance/clock-in');
        $this->actingAs($employee)->postJson('/api/attendance/clock-out');
        $dayId = $this->actingAs($employee)->getJson('/api/attendance/today')->json('id');

        $yearMonth = $today->format('Y-m');

        $submit = $this->actingAs($employee)->postJson("/api/attendance/months/{$yearMonth}/submit", [
            'approver_user_id' => $approver->id,
        ]);
        $submit->assertSuccessful()->assertJsonPath('status', 'submitted');
        $monthId = AttendanceMonth::query()->where('user_id', $employee->id)->where('year_month', $yearMonth)->first()->id;

        $workflowRequestId = WorkflowRequest::query()
            ->where('subject_type', 'attendance_month')
            ->where('subject_id', $monthId)
            ->value('id');

        $lockEvent = EloquentStoredEvent::query()
            ->where('aggregate_uuid', $monthId)
            ->where('event_class', 'attendance_month.locked')
            ->firstOrFail();
        $this->assertSame($workflowRequestId, $lockEvent->event_properties['workflowRequestId']);
        $this->assertSame($workflowRequestId, DB::table('attendance_locks')
            ->where('user_id', $employee->id)
            ->value('workflow_request_id'));

        // 承認依頼の通知には、統合承認一覧の該当明細へのリンクが付く。
        $approverNotifications = $this->actingAs($approver)->getJson('/api/notifications/mine')->json('data');
        $this->assertStringEndsWith("/approvals?requestId={$workflowRequestId}", $approverNotifications[0]['detail_url']);

        $this->actingAs($employee)->getJson("/api/attendance/days/{$dayId}")->assertJsonPath('is_locked', true);
        $this->actingAs($employee)->putJson("/api/attendance/days/{$dayId}", [
            'reason' => '提出済み後の編集テスト(拒否されるべき)',
        ])->assertStatus(422);

        $this->actingAs($approver)->postJson("/api/attendance-months/{$monthId}/approve")
            ->assertOk()->assertJsonPath('status', 'approved');

        $previousMonthDay = AttendanceDay::query()->create([
            'user_id' => $employee->id,
            'work_date' => $today->copy()->startOfMonth()->subDay()->toDateString(),
        ]);
        $nextMonthDay = AttendanceDay::query()->create([
            'user_id' => $employee->id,
            'work_date' => $today->copy()->addMonthNoOverflow()->startOfMonth()->toDateString(),
        ]);

        // 承認完了の通知には、当該月の月次勤怠画面へのリンクが付く。
        $employeeNotifications = $this->actingAs($employee)->getJson('/api/notifications/mine')->json('data');
        $this->assertStringEndsWith("/attendance/months/{$yearMonth}", $employeeNotifications[0]['detail_url']);

        $this->assignRole($admin, Role::query()->create(['code' => Role::ADMIN, 'name' => '管理者']));
        $this->actingAs($admin)->postJson("/api/attendance-months/{$monthId}/close")
            ->assertOk()->assertJsonPath('status', 'closed');

        // 締め後の編集可否は月次の状態で判定する(attendance_days.locked_atは廃止)。対象月外の日は編集可能のまま。
        $this->actingAs($employee)->getJson("/api/attendance/days/{$previousMonthDay->id}")->assertJsonPath('is_locked', false);
        $this->actingAs($employee)->getJson("/api/attendance/days/{$nextMonthDay->id}")->assertJsonPath('is_locked', false);

        $dayResponse = $this->actingAs($employee)->getJson("/api/attendance/days/{$dayId}");
        $dayResponse->assertJsonPath('is_locked', true);

        $editAfterClose = $this->actingAs($employee)->putJson("/api/attendance/days/{$dayId}", [
            'reason' => '締め後の編集テスト',
        ]);
        $editAfterClose->assertStatus(422);
    }

    /**
     * UC-A010: 差戻し理由は通知だけでなく、申請者側の月次勤怠画面(GET /attendance/months/{yearMonth})
     * にも表示できるよう、attendance_monthsのProjectionに保持する。再提出すると前回の差戻し理由は
     * 表示されなくなる(新しい提出サイクルに前回の理由を持ち越さない)。
     */
    public function test_return_comment_is_shown_on_the_month_and_cleared_on_resubmission(): void
    {
        $employee = User::factory()->create();
        $approver = User::factory()->create();
        $today = Carbon::today($employee->timezone);
        $yearMonth = $today->format('Y-m');

        $this->actingAs($employee)->postJson('/api/attendance/clock-in')->assertSuccessful();
        $this->actingAs($employee)->postJson('/api/attendance/clock-out')->assertSuccessful();

        $this->actingAs($employee)->postJson("/api/attendance/months/{$yearMonth}/submit", [
            'approver_user_id' => $approver->id,
        ])->assertSuccessful();
        $monthId = AttendanceMonth::query()->where('user_id', $employee->id)->where('year_month', $yearMonth)->first()->id;

        $this->actingAs($approver)->postJson("/api/attendance-months/{$monthId}/return", [
            'comment' => '休憩時間の入力に不備があります',
        ])->assertOk()->assertJsonPath('status', 'returned');

        $monthResponse = $this->actingAs($employee)->getJson("/api/attendance/months/{$yearMonth}");
        $monthResponse->assertSuccessful();
        $this->assertSame('休憩時間の入力に不備があります', $monthResponse->json('month.return_comment'));

        $this->actingAs($employee)->postJson("/api/attendance/months/{$yearMonth}/submit", [
            'approver_user_id' => $approver->id,
        ])->assertSuccessful()->assertJsonPath('status', 'submitted');

        $resubmittedResponse = $this->actingAs($employee)->getJson("/api/attendance/months/{$yearMonth}");
        $this->assertNull($resubmittedResponse->json('month.return_comment'));
    }

    /**
     * UC-A010関連: 提出済み・差戻し済みの申請(workflow_request)を「取り消す」ことができる。
     * 取り消すと対象の月次勤怠も未提出へ戻り、再提出できる(取り消し後もattendance_monthsが
     * 提出済み/差戻し済みのまま取り残されない)。
     */
    public function test_cancelling_a_submitted_request_returns_the_month_to_not_submitted(): void
    {
        $employee = User::factory()->create();
        $approver = User::factory()->create();
        $today = Carbon::today($employee->timezone);
        $yearMonth = $today->format('Y-m');

        $this->actingAs($employee)->postJson('/api/attendance/clock-in')->assertSuccessful();
        $this->actingAs($employee)->postJson('/api/attendance/clock-out')->assertSuccessful();
        $this->grantSelfPermission($employee, 'attendance.submission_revoke');

        $this->actingAs($employee)->postJson("/api/attendance/months/{$yearMonth}/submit", [
            'approver_user_id' => $approver->id,
        ])->assertSuccessful()->assertJsonPath('status', 'submitted');
        $monthId = AttendanceMonth::query()->where('user_id', $employee->id)->where('year_month', $yearMonth)->first()->id;

        $workflowRequestId = WorkflowRequest::query()
            ->where('subject_type', 'attendance_month')
            ->where('subject_id', $monthId)
            ->value('id');

        $this->actingAs($employee)->postJson("/api/workflow-requests/{$workflowRequestId}/cancel", [
            'reason' => '内容を見直したいので取り消します',
        ])->assertOk()->assertJsonPath('status', 'cancelled');

        $monthResponse = $this->actingAs($employee)->getJson("/api/attendance/months/{$yearMonth}");
        $monthResponse->assertSuccessful();
        $this->assertSame('not_submitted', $monthResponse->json('month.status'));

        $this->actingAs($employee)->postJson("/api/attendance/months/{$yearMonth}/submit", [
            'approver_user_id' => $approver->id,
        ])->assertSuccessful()->assertJsonPath('status', 'submitted');
    }

    /**
     * 承認者に自分自身を指定して月次勤怠を提出した場合、承認待ちのまま留め置かず
     * 提出と同時に承認をスキップして確定させる(root CLAUDE.md「承認者は都度指定」の運用として、
     * 自分を承認者に指定するケース自体は許容しつつ、実際には承認されない申請が残らないようにする)。
     */
    public function test_submitting_a_month_with_self_as_approver_skips_approval(): void
    {
        $employee = User::factory()->create();
        // 自己承認は承認の権限(approval.execute)があるときだけ。
        $this->grantApprovalPermission($employee, 'global');
        $today = Carbon::today($employee->timezone);
        $yearMonth = $today->format('Y-m');

        $this->actingAs($employee)->postJson('/api/attendance/clock-in')->assertSuccessful();
        $this->actingAs($employee)->postJson('/api/attendance/clock-out')->assertSuccessful();

        $this->actingAs($employee)->postJson("/api/attendance/months/{$yearMonth}/submit", [
            'approver_user_id' => $employee->id,
        ])->assertSuccessful()->assertJsonPath('status', 'approved');
    }

    /** 承認の権限が無い申請者は、自分を承認者にした月次提出が承認者欄の422になり、月次勤怠は作られない。 */
    public function test_submitting_a_month_with_self_as_approver_without_the_permission_is_rejected(): void
    {
        $employee = User::factory()->create();
        $yearMonth = Carbon::today($employee->timezone)->format('Y-m');
        $this->actingAs($employee)->postJson('/api/attendance/clock-in')->assertSuccessful();
        $this->actingAs($employee)->postJson('/api/attendance/clock-out')->assertSuccessful();
        $this->revokeApprovalBaseline($employee);

        $this->postJson("/api/attendance/months/{$yearMonth}/submit", ['approver_user_id' => $employee->id])
            ->assertStatus(422)->assertJsonValidationErrors(['approver_user_id']);
        $this->assertNull(AttendanceMonth::query()->where('user_id', $employee->id)->where('year_month', $yearMonth)->first());
    }

    /**
     * UC-A008: 出勤中・休憩中のまま退勤していない日(打刻漏れ・退勤忘れ)が対象月にある間は
     * 提出できない。
     */
    public function test_submitting_a_month_with_an_unfinished_day_is_rejected(): void
    {
        $employee = User::factory()->create();
        $approver = User::factory()->create();
        $today = Carbon::today($employee->timezone);

        $this->actingAs($employee)->postJson('/api/attendance/clock-in');

        $yearMonth = $today->format('Y-m');
        $submit = $this->actingAs($employee)->postJson("/api/attendance/months/{$yearMonth}/submit", [
            'approver_user_id' => $approver->id,
        ]);

        $submit->assertStatus(422);
        $this->assertNull(AttendanceMonth::query()->where('user_id', $employee->id)->where('year_month', $yearMonth)->first());
    }

    /**
     * UC-A011: 締め処理は承認者本人だけでなく管理部(admin・hr_staff)全体の作業のため、
     * 「承認待ち」一覧には自分が承認者の提出済み月次に加え、承認者を問わず全社員の
     * 承認済み(締め処理待ち)月次もadmin・hr_staffになら表示される必要がある。
     */
    public function test_months_to_approve_lists_own_submitted_and_all_approved_months_for_admin(): void
    {
        $employee = User::factory()->create();
        $approver = User::factory()->create();
        $admin = User::factory()->create();
        $this->assignRole($admin, Role::query()->create(['code' => Role::ADMIN, 'name' => '管理者']));
        $today = Carbon::today($employee->timezone);

        $this->actingAs($employee)->postJson('/api/attendance/clock-in');
        $this->actingAs($employee)->postJson('/api/attendance/clock-out');

        $yearMonth = $today->format('Y-m');
        $this->actingAs($employee)->postJson("/api/attendance/months/{$yearMonth}/submit", [
            'approver_user_id' => $approver->id,
        ]);
        $monthId = AttendanceMonth::query()->where('user_id', $employee->id)->where('year_month', $yearMonth)->first()->id;

        // 提出直後: 承認者には見えるが、承認者ではないadminにはまだ見えない。
        $this->actingAs($approver)->getJson('/api/attendance/months/to-approve')->assertJsonCount(1, 'data');
        $this->actingAs($admin)->getJson('/api/attendance/months/to-approve')->assertJsonCount(0, 'data');

        $this->actingAs($approver)->postJson("/api/attendance-months/{$monthId}/approve")->assertOk();

        // 承認後: 承認者(admin・hr_staffではない)の一覧からは消えるが、adminには
        // 自分が承認者かどうかに関わらず締め処理待ちとして表示される。
        $this->actingAs($approver)->getJson('/api/attendance/months/to-approve')->assertJsonCount(0, 'data');
        $this->actingAs($admin)->getJson('/api/attendance/months/to-approve')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.status', 'approved');
    }

    /**
     * 管理者は自分以外の社員の週次・月次勤怠も`user_id`を指定して参照できる
     * (docs/07-usecases-attendance.md UC-A006/UC-A007を管理者にも拡張)。管理者以外は
     * 他の社員を指定すると403になる。
     */
    public function test_admin_can_view_another_employees_week_and_month(): void
    {
        $employee = User::factory()->create();
        $other = User::factory()->create();
        $today = Carbon::today($other->timezone);

        $this->actingAs($other)->postJson('/api/attendance/clock-in')->assertSuccessful();
        $this->actingAs($other)->postJson('/api/attendance/clock-out')->assertSuccessful();

        $this->actingAs($employee)->getJson("/api/attendance/week?start_date={$today->toDateString()}&user_id={$other->id}")
            ->assertForbidden();
        $this->actingAs($employee)->getJson("/api/attendance/months/{$today->format('Y-m')}?user_id={$other->id}")
            ->assertForbidden();

        $admin = User::factory()->create();
        $this->assignRole($admin, Role::query()->create(['code' => Role::ADMIN, 'name' => '管理者']));

        $weekResponse = $this->actingAs($admin)->getJson("/api/attendance/week?start_date={$today->toDateString()}&user_id={$other->id}");
        $weekResponse->assertSuccessful();
        $this->assertSame([$other->id], array_values(array_unique(array_column($weekResponse->json(), 'user_id'))));

        $monthResponse = $this->actingAs($admin)->getJson("/api/attendance/months/{$today->format('Y-m')}?user_id={$other->id}");
        $monthResponse->assertSuccessful();
        $this->assertSame($other->id, $monthResponse->json('days.0.user_id'));
    }

    /**
     * UC-A009: 承認者は都度指定され、adminとは限らない(CLAUDE.md「承認者は都度指定」)。
     * 承認者に指定された月次については、月次・週次・日次・打刻ログを参照できる(承認前に
     * 実際の勤務表・打刻を確認できるようにするため)。ただし閲覧のみで、編集はできない。
     */
    public function test_approver_can_view_but_not_edit_the_assigned_months_attendance(): void
    {
        $employee = User::factory()->create();
        $approver = User::factory()->create();
        $unrelated = User::factory()->create();
        $today = Carbon::today($employee->timezone);
        $yearMonth = $today->format('Y-m');

        $this->actingAs($employee)->postJson('/api/attendance/clock-in')->assertSuccessful();
        $this->actingAs($employee)->postJson('/api/attendance/clock-out')->assertSuccessful();
        $dayId = $this->actingAs($employee)->getJson('/api/attendance/today')->json('id');

        $this->actingAs($employee)->postJson("/api/attendance/months/{$yearMonth}/submit", [
            'approver_user_id' => $approver->id,
        ])->assertSuccessful();

        // 承認者は月次・週次・日次・打刻ログを閲覧できる。
        $this->actingAs($approver)->getJson("/api/attendance/months/{$yearMonth}?user_id={$employee->id}")
            ->assertSuccessful()
            ->assertJsonPath('month.user_id', $employee->id);

        $this->actingAs($approver)->getJson("/api/attendance/week?start_date={$today->toDateString()}&user_id={$employee->id}")
            ->assertSuccessful();

        $this->actingAs($approver)->getJson("/api/attendance/days/{$dayId}")
            ->assertSuccessful();

        $this->actingAs($approver)->getJson("/api/attendance-punches?user_id={$employee->id}&from={$yearMonth}-01&to={$yearMonth}-28")
            ->assertSuccessful();

        // 期間を指定しない打刻ログ参照は、承認者であっても許可しない(無制限の閲覧範囲になるため)。
        $this->actingAs($approver)->getJson("/api/attendance-punches?user_id={$employee->id}")
            ->assertForbidden();

        // 承認者であっても編集はできない。
        $this->actingAs($approver)->putJson("/api/attendance/days/{$dayId}", ['reason' => '承認者による編集テスト'])
            ->assertForbidden();

        // 承認者に指定されていない社員は、閲覧もできない。
        $this->actingAs($unrelated)->getJson("/api/attendance/months/{$yearMonth}?user_id={$employee->id}")
            ->assertForbidden();
    }

    /**
     * `/attendance/months/user/{userId}`は管理者向けの月次一覧(月の選択画面用)で、
     * ルートの`role:admin`ミドルウェアにより管理者以外は本人でも403になる。
     */
    public function test_admin_can_list_months_for_another_employee(): void
    {
        $employee = User::factory()->create();
        $approver = User::factory()->create();
        $admin = User::factory()->create();
        $this->assignRole($admin, Role::query()->create(['code' => Role::ADMIN, 'name' => '管理者']));
        $today = Carbon::today($employee->timezone);

        $this->actingAs($employee)->postJson('/api/attendance/clock-in');
        $this->actingAs($employee)->postJson('/api/attendance/clock-out');
        $yearMonth = $today->format('Y-m');
        $this->actingAs($employee)->postJson("/api/attendance/months/{$yearMonth}/submit", [
            'approver_user_id' => $approver->id,
        ])->assertSuccessful();

        $this->actingAs($employee)->getJson("/api/attendance/months/user/{$employee->id}")->assertForbidden();

        $response = $this->actingAs($admin)->getJson("/api/attendance/months/user/{$employee->id}");
        $response->assertSuccessful()->assertJsonCount(1);
        $this->assertSame($yearMonth, $response->json('0.year_month'));
    }
}
