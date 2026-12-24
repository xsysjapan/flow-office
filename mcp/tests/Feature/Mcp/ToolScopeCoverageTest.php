<?php

namespace Tests\Feature\Mcp;

use App\Mcp\Tools\FlowOfficeTool;
use Tests\TestCase;

/**
 * 決定7(縮小で連携が失効しない)の監査。
 *
 * ツールが実際に叩くbackendエンドポイントに必要な `ability:`(backend/routes/api.php)を、ツールの
 * requiredScopes() が包含していること。包含していないと、縮小したtokenでbackendが403を返し、ツールがエラーになる
 * (403では連携は失効しない)。requiredScopesの側を正す。
 *
 * 下の表は各ツールの run()・ユースケース・applier を読んで作った(backendの呼び出し先とability)。
 * ツールを追加・変更したら、この表も合わせて更新する。表に無いツールがあれば失敗させる(監査漏れ防止)。
 * `profile:self:read` は全連携で必須のため、どのツールでも許可されているものとして扱う。
 */
class ToolScopeCoverageTest extends TestCase
{
    /**
     * ツール => backendの呼び出し [HTTP, パス, 必要なability]。ability は null にしない(test_no_call_has_a_null_ability で確かめる)。
     * 存在しないAPI・ability指定の無いAPIを呼ぶツールは、限定トークンで403を受けてツールがエラーになるため入れない。
     *
     * @var array<string, array<int, array{0: string, 1: string, 2: string}>>
     */
    private const BACKEND_CALLS = [
        'Profile/GetMyProfileTool' => [['GET', '/auth/me', 'profile:self:read']],
        'Attendance/GetMyAttendanceDayTool' => [['GET', '/attendance/months/{yearMonth}', 'attendance:self:read']],
        'Attendance/GetMyAttendanceMonthTool' => [['GET', '/attendance/months/{yearMonth}', 'attendance:self:read']],
        'Attendance/GetMyMonthlySummaryTool' => [['GET', '/attendance/months/{yearMonth}', 'attendance:self:read']],
        'Attendance/GetMyMonthlyAttendanceStatusTool' => [['GET', '/attendance/months/{yearMonth}', 'attendance:self:read']],
        'Attendance/GetMyAttendanceEventsTool' => [['GET', '/attendance-punches', 'attendance:self:read']],
        // kind別の呼び先。shift_swap は backend の Feature workflow.requests が無い会社では呼ばない(ツール側で /access/me を見て案内を返す)。
        'Attendance/GetMyLeaveRequestsTool' => [
            ['GET', '/paid-leave/requests/mine', 'leave:self:read'],
            ['GET', '/special-leave/requests/mine', 'leave:self:read'],
            ['GET', '/compensatory-leave/requests/mine', 'leave:self:read'],
            ['GET', '/shift-swap/requests/mine', 'leave:self:read'],
        ],
        'Attendance/GetMyLeaveBalanceTool' => [['GET', '/leave/balance/mine', 'leave:self:read']],
        // 必要スコープは profile:self:read のみ。ブロック単位の追加許可(attendance・leave・notifications・tasks)は backend が判定し、許可が無いブロックは省かれる(403にならない)。
        'Attendance/GetMyOverviewTool' => [['GET', '/me/overview', 'profile:self:read']],
        'Attendance/GetMyCalendarTool' => [
            ['GET', '/auth/me', 'profile:self:read'],
            ['GET', '/employee-calendar-entries', 'schedule:self:read'],
        ],
        'Attendance/GetMyWorkScheduleTool' => [
            ['GET', '/auth/me', 'profile:self:read'],
            ['GET', '/employee-calendar-entries', 'schedule:self:read'],
        ],
        'Approval/ListApproverCandidatesTool' => [['GET', '/users/search', 'approver:search']],
        // punched_at を指定したときは POST /attendance-punches(時刻指定の打刻。同じ attendance:self:clock)。
        'Clock/ClockInTool' => [['POST', '/attendance/clock-in', 'attendance:self:clock'], ['POST', '/attendance-punches', 'attendance:self:clock']],
        'Clock/ClockOutTool' => [['POST', '/attendance/clock-out', 'attendance:self:clock'], ['POST', '/attendance-punches', 'attendance:self:clock']],
        'Clock/StartBreakTool' => [['POST', '/attendance/break/start', 'attendance:self:clock'], ['POST', '/attendance-punches', 'attendance:self:clock']],
        'Clock/EndBreakTool' => [['POST', '/attendance/break/end', 'attendance:self:clock'], ['POST', '/attendance-punches', 'attendance:self:clock']],
        'Punch/CorrectAttendancePunchTool' => [['PUT', '/attendance-punches/{attendancePunch}', 'attendance:self:punch_correct']],
        'Punch/DeleteAttendancePunchTool' => [['DELETE', '/attendance-punches/{attendancePunch}', 'attendance:self:punch_correct']],
        // 休暇の申請・取消は kind別の呼び先。直接申請と承認経路(/workflow)の両方を leave:self:create で呼ぶ。
        'Leave/RequestLeaveTool' => [
            ['POST', '/paid-leave/requests', 'leave:self:create'],
            ['POST', '/paid-leave/requests/workflow', 'leave:self:create'],
            ['POST', '/special-leave/requests', 'leave:self:create'],
            ['POST', '/special-leave/requests/workflow', 'leave:self:create'],
            ['POST', '/compensatory-leave/requests', 'leave:self:create'],
            ['POST', '/compensatory-leave/requests/workflow', 'leave:self:create'],
            ['POST', '/shift-swap/requests', 'leave:self:create'],
            ['POST', '/shift-swap/requests/workflow', 'leave:self:create'],
        ],
        'Leave/CancelLeaveRequestTool' => [
            ['POST', '/paid-leave/requests/{paidLeaveRequest}/cancel', 'leave:self:create'],
            ['POST', '/special-leave/requests/{specialLeaveRequest}/cancel', 'leave:self:create'],
            ['POST', '/compensatory-leave/requests/{compensatoryLeaveRequest}/cancel', 'leave:self:create'],
            ['POST', '/shift-swap/requests/{shiftSwapRequest}/cancel', 'leave:self:create'],
        ],
        'Approval/ListPendingApprovalsTool' => [['GET', '/workflow-requests/to-approve', 'approvals:self:read']],
        'Approval/GetApprovalRequestTool' => [['GET', '/workflow-requests/{workflowRequest}', 'approvals:self:read']],
        'Approval/ApproveRequestTool' => [['POST', '/workflow-requests/{workflowRequest}/approve', 'approvals:self:decide']],
        'Approval/ReturnRequestTool' => [['POST', '/workflow-requests/{workflowRequest}/return', 'approvals:self:decide']],
        'Approval/RejectRequestTool' => [['POST', '/workflow-requests/{workflowRequest}/reject', 'approvals:self:decide']],
        'ImportSession/PreviewAttendanceImportTool' => [['POST', '/attendance/import-preview', 'report:self:import']],
        // 反映は AttendanceDraftDayApplier: 月の取得(GET)と日次の作成・更新(POST/PUT)を呼ぶ。
        'ImportSession/ApplyImportToMonthlyDraftTool' => [
            ['GET', '/auth/me', 'profile:self:read'],
            ['GET', '/attendance/months/{yearMonth}', 'attendance:self:read'],
            ['POST', '/attendance/days', 'attendance:self:update'],
            ['PUT', '/attendance/days/{attendanceDay}', 'attendance:self:update'],
        ],
        'ImportSession/CreateAttendanceImportSessionTool' => [],
        'ImportSession/CompareImportWithExistingAttendanceTool' => [],
        'ImportSession/GetAttendanceImportStatusTool' => [],
        'ImportSession/UploadAttendanceImportDataTool' => [],
        'MonthlyDraft/CreateAttendanceDayDraftTool' => [
            ['GET', '/auth/me', 'profile:self:read'],
            ['GET', '/attendance/months/{yearMonth}', 'attendance:self:read'],
            ['POST', '/attendance/days', 'attendance:self:update'],
            ['PUT', '/attendance/days/{attendanceDay}', 'attendance:self:update'],
        ],
        'MonthlyDraft/BulkUpdateAttendanceDaysTool' => [
            ['GET', '/auth/me', 'profile:self:read'],
            ['GET', '/attendance/months/{yearMonth}', 'attendance:self:read'],
            ['POST', '/attendance/days', 'attendance:self:update'],
            ['PUT', '/attendance/days/{attendanceDay}', 'attendance:self:update'],
        ],
        'MonthlyDraft/UpdateAttendanceDayDraftTool' => [
            ['GET', '/auth/me', 'profile:self:read'],
            ['GET', '/attendance/months/{yearMonth}', 'attendance:self:read'],
            ['POST', '/attendance/days', 'attendance:self:update'],
            ['PUT', '/attendance/days/{attendanceDay}', 'attendance:self:update'],
        ],
        'MonthlyDraft/DeleteAttendanceDayDraftTool' => [['DELETE', '/attendance/days/{attendanceDay}', 'attendance:self:update']],
        'MonthlyDraft/SubmitMonthlyAttendanceTool' => [['POST', '/attendance/months/{yearMonth}/submit', 'attendance:self:submit']],
        'MonthlyDraft/CancelMonthlyAttendanceSubmissionTool' => [],
        'MonthlyDraft/ValidateMonthlyAttendanceTool' => [],
        'MonthlyDraft/ConfirmAttendanceDraftFieldTool' => [],
        'MonthlyDraft/ListAttendanceDraftFieldsTool' => [],
        'MonthlyDraft/GetMonthlyAttendanceDraftTool' => [],
        'MonthlyDraft/ListMyMonthlyAttendanceDraftsTool' => [],
        'MonthlyDraft/CreateMonthlyAttendanceDraftTool' => [],
    ];

    /** @return string[] App\Mcp\Tools 配下の全ツールクラス */
    private function allToolClasses(): array
    {
        $classes = [];
        foreach (glob(app_path('Mcp/Tools/*/*Tool.php')) as $file) {
            $classes[] = 'App\\Mcp\\Tools\\'.basename(dirname($file)).'\\'.basename($file, '.php');
        }

        return $classes;
    }

    public function test_every_tool_is_listed_in_the_audit_table(): void
    {
        $classes = array_values(array_filter($this->allToolClasses(), fn (string $class) => is_subclass_of($class, FlowOfficeTool::class)));
        $listed = array_map(fn (string $key) => 'App\\Mcp\\Tools\\'.str_replace('/', '\\', $key), array_keys(self::BACKEND_CALLS));

        sort($classes);
        sort($listed);
        $this->assertSame($classes, $listed, '表に無い、または存在しないツールがあります(BACKEND_CALLSを更新する)');
    }

    public function test_no_call_has_a_null_ability(): void
    {
        foreach (self::BACKEND_CALLS as $key => $calls) {
            foreach ($calls as [$method, $path, $ability]) {
                $this->assertNotNull($ability, "{$key} ({$method} {$path}) に ability が無い。存在しないAPI・ability無しのAPIは呼ばない。");
            }
        }
    }

    public function test_required_scopes_cover_the_backend_abilities_each_tool_calls(): void
    {
        foreach (self::BACKEND_CALLS as $key => $calls) {
            $class = 'App\\Mcp\\Tools\\'.str_replace('/', '\\', $key);
            /** @var FlowOfficeTool $tool */
            $tool = app($class);
            $required = [...$tool->requiredScopes(), 'profile:self:read'];

            foreach ($calls as [$method, $path, $ability]) {
                $this->assertContains(
                    $ability,
                    $required,
                    "{$tool->name()} ({$method} {$path}) は {$ability} を必要とするが、requiredScopes() に無い。縮小された連携が403でツールのエラーになるため。"
                );
            }
        }
    }
}
