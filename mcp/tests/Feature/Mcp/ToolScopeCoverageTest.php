<?php

namespace Tests\Feature\Mcp;

use App\Mcp\Tools\FlowOfficeTool;
use Tests\TestCase;

/**
 * 決定7(縮小で連携が失効しない)の監査。
 *
 * ツールが実際に叩くbackendエンドポイントに必要な `ability:`(backend/routes/api.php)を、ツールの
 * requiredScopes() が包含していること。包含していないと、縮小したtokenでbackendが403を返し、mcpが
 * 連携ごと失効させる(TokenRevoker)。失効条件(401/403)自体は変えず、requiredScopesの側を正す。
 *
 * 下の表は各ツールの run()・ユースケース・applier を読んで作った(backendの呼び出し先とability)。
 * ツールを追加・変更したら、この表も合わせて更新する。表に無いツールがあれば失敗させる(監査漏れ防止)。
 * `profile:self:read` は全連携で必須のため、どのツールでも許可されているものとして扱う。
 */
class ToolScopeCoverageTest extends TestCase
{
    /**
     * ツール => backendの呼び出し [HTTP, パス, 必要なability]。ability が null は、backendに ability: 指定が無い
     * (権限(permission)のみ)か、backendにルートが無いもの(下のコメント参照)。
     *
     * @var array<string, array<int, array{0: string, 1: string, 2: string|null}>>
     */
    private const BACKEND_CALLS = [
        'Profile/GetMyProfileTool' => [['GET', '/auth/me', 'profile:self:read']],
        'Attendance/GetMyAttendanceDayTool' => [['GET', '/attendance/months/{yearMonth}', 'attendance:self:read']],
        'Attendance/GetMyAttendanceMonthTool' => [['GET', '/attendance/months/{yearMonth}', 'attendance:self:read']],
        'Attendance/GetMyMonthlySummaryTool' => [['GET', '/attendance/months/{yearMonth}', 'attendance:self:read']],
        'Attendance/GetMyMonthlyAttendanceStatusTool' => [['GET', '/attendance/months/{yearMonth}', 'attendance:self:read']],
        'Attendance/GetMyAttendanceEventsTool' => [['GET', '/attendance-punches', 'attendance:self:read']],
        'Attendance/GetMyLeaveRequestsTool' => [['GET', '/paid-leave/requests/mine', 'leave:self:read']],
        // backendに /work-calendars は無い(既存の不整合。別件として報告)。ability は付与されない。
        'Attendance/GetMyCalendarTool' => [['GET', '/work-calendars', null]],
        // backendに /employee-shift-assignments は無い(既存の不整合。別件として報告)。
        'Attendance/GetMyWorkScheduleTool' => [
            ['GET', '/auth/me', 'profile:self:read'],
            ['GET', '/employee-shift-assignments', null],
        ],
        'Approval/ListApproverCandidatesTool' => [['GET', '/users/search', 'approver:search']],
        'Clock/ClockInTool' => [['POST', '/attendance/clock-in', 'attendance:self:clock']],
        'Clock/ClockOutTool' => [['POST', '/attendance/clock-out', 'attendance:self:clock']],
        'Clock/StartBreakTool' => [['POST', '/attendance/break/start', 'attendance:self:clock']],
        'Clock/EndBreakTool' => [['POST', '/attendance/break/end', 'attendance:self:clock']],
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
        // backendの日次削除ルートは ability: 指定が無く permission:attendance.update のみ。
        'MonthlyDraft/DeleteAttendanceDayDraftTool' => [['DELETE', '/attendance/days/{attendanceDay}', null]],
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

    public function test_required_scopes_cover_the_backend_abilities_each_tool_calls(): void
    {
        foreach (self::BACKEND_CALLS as $key => $calls) {
            $class = 'App\\Mcp\\Tools\\'.str_replace('/', '\\', $key);
            /** @var FlowOfficeTool $tool */
            $tool = app($class);
            $required = [...$tool->requiredScopes(), 'profile:self:read'];

            foreach ($calls as [$method, $path, $ability]) {
                if ($ability === null) {
                    continue;
                }
                $this->assertContains(
                    $ability,
                    $required,
                    "{$tool->name()} ({$method} {$path}) は {$ability} を必要とするが、requiredScopes() に無い。縮小された連携が403で失効するため。"
                );
            }
        }
    }
}
