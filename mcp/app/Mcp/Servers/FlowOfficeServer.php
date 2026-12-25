<?php

namespace App\Mcp\Servers;

use App\Mcp\Tools\Approval\ApproveRequestTool;
use App\Mcp\Tools\Approval\GetApprovalRequestTool;
use App\Mcp\Tools\Approval\ListApproverCandidatesTool;
use App\Mcp\Tools\Approval\ListPendingApprovalsTool;
use App\Mcp\Tools\Approval\RejectRequestTool;
use App\Mcp\Tools\Approval\ReturnRequestTool;
use App\Mcp\Tools\Attendance\GetMyAttendanceDayTool;
use App\Mcp\Tools\Attendance\GetMyAttendanceEventsTool;
use App\Mcp\Tools\Attendance\GetMyAttendanceMonthTool;
use App\Mcp\Tools\Attendance\GetMyCalendarTool;
use App\Mcp\Tools\Attendance\GetMyLeaveBalanceTool;
use App\Mcp\Tools\Attendance\GetMyLeaveRequestsTool;
use App\Mcp\Tools\Attendance\GetMyMonthlyAttendanceStatusTool;
use App\Mcp\Tools\Attendance\GetMyMonthlySummaryTool;
use App\Mcp\Tools\Attendance\GetMyOverviewTool;
use App\Mcp\Tools\Attendance\GetMyWorkScheduleTool;
use App\Mcp\Tools\Clock\ClockInTool;
use App\Mcp\Tools\Clock\ClockOutTool;
use App\Mcp\Tools\Clock\EndBreakTool;
use App\Mcp\Tools\Clock\StartBreakTool;
use App\Mcp\Tools\ImportSession\ApplyImportToMonthlyDraftTool;
use App\Mcp\Tools\ImportSession\CompareImportWithExistingAttendanceTool;
use App\Mcp\Tools\ImportSession\CreateAttendanceImportSessionTool;
use App\Mcp\Tools\ImportSession\GetAttendanceImportStatusTool;
use App\Mcp\Tools\ImportSession\PreviewAttendanceImportTool;
use App\Mcp\Tools\ImportSession\UploadAttendanceImportDataTool;
use App\Mcp\Tools\Leave\CancelLeaveRequestTool;
use App\Mcp\Tools\Leave\RequestLeaveTool;
use App\Mcp\Tools\MonthlyDraft\BulkUpdateAttendanceDaysTool;
use App\Mcp\Tools\MonthlyDraft\CancelMonthlyAttendanceSubmissionTool;
use App\Mcp\Tools\MonthlyDraft\ConfirmAttendanceDraftFieldTool;
use App\Mcp\Tools\MonthlyDraft\CreateAttendanceDayDraftTool;
use App\Mcp\Tools\MonthlyDraft\CreateMonthlyAttendanceDraftTool;
use App\Mcp\Tools\MonthlyDraft\DeleteAttendanceDayDraftTool;
use App\Mcp\Tools\MonthlyDraft\GetMonthlyAttendanceDraftTool;
use App\Mcp\Tools\MonthlyDraft\ListAttendanceDraftFieldsTool;
use App\Mcp\Tools\MonthlyDraft\ListMyMonthlyAttendanceDraftsTool;
use App\Mcp\Tools\MonthlyDraft\SubmitMonthlyAttendanceTool;
use App\Mcp\Tools\MonthlyDraft\UpdateAttendanceDayDraftTool;
use App\Mcp\Tools\MonthlyDraft\ValidateMonthlyAttendanceTool;
use App\Mcp\Tools\Profile\GetMyProfileTool;
use App\Mcp\Tools\Punch\CorrectAttendancePunchTool;
use App\Mcp\Tools\Punch\DeleteAttendancePunchTool;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Tools\ToolSearch;

/**
 * flow-office勤怠MCPサーバー(laravel/mcp)。tools/list に載せるのは次の業務ツール10個と標準の search_tools・execute_tools だけで、
 * 残りは標準のToolSearch(search_tools・execute_tools)配下の遅延ロード対象にする(業務ツール全体は43個)。
 *
 * - 頻用ツール(従来の定義のまま): get_my_attendance_day・get_my_attendance_month・clock_in・clock_out
 * - 破壊的な更新ツール: submit_monthly_attendance・cancel_monthly_attendance_submission・
 *   delete_attendance_day_draft・apply_import_to_monthly_draft・delete_attendance_punch・approve_request。execute_tools の注釈は IsOpenWorld のみで、
 *   遅延ロード対象の個別の注釈(破壊的か)はクライアントから見えないため、確認動作を効かせたい
 *   破壊的ツールは遅延ロードに入れず直接公開する(tools/call)。
 *
 * ツールを追加するときは、頻用・破壊的なものだけを直接公開側へ、それ以外は ToolSearch 配下へ置く
 * (mcp/README.md「ツール変更時の手順」)。
 */
class FlowOfficeServer extends Server
{
    protected string $name = 'flow-office-mcp';

    protected string $version = '1.0.0';

    protected string $instructions = 'flow-officeの勤怠を、ログイン中の本人として参照・操作するためのサーバーです。'
        .'直接使えるツールのほかに、search_tools で検索し execute_tools で実行するツールがあります。'
        .'提出・取消・削除などはユーザーの明示的な指示があるときだけ実行してください。';

    protected array $tools = [
        GetMyAttendanceDayTool::class,
        GetMyAttendanceMonthTool::class,
        ClockInTool::class,
        ClockOutTool::class,
        SubmitMonthlyAttendanceTool::class,
        CancelMonthlyAttendanceSubmissionTool::class,
        DeleteAttendanceDayDraftTool::class,
        ApplyImportToMonthlyDraftTool::class,
        DeleteAttendancePunchTool::class,
        ApproveRequestTool::class,
        ToolSearch::class => [
            GetMyProfileTool::class,
            GetMyAttendanceEventsTool::class,
            GetMyWorkScheduleTool::class,
            GetMyCalendarTool::class,
            GetMyLeaveRequestsTool::class,
            GetMyLeaveBalanceTool::class,
            GetMyOverviewTool::class,
            GetMyMonthlySummaryTool::class,
            GetMyMonthlyAttendanceStatusTool::class,
            StartBreakTool::class,
            EndBreakTool::class,
            CreateMonthlyAttendanceDraftTool::class,
            ListMyMonthlyAttendanceDraftsTool::class,
            GetMonthlyAttendanceDraftTool::class,
            CreateAttendanceDayDraftTool::class,
            UpdateAttendanceDayDraftTool::class,
            BulkUpdateAttendanceDaysTool::class,
            ValidateMonthlyAttendanceTool::class,
            ListAttendanceDraftFieldsTool::class,
            ConfirmAttendanceDraftFieldTool::class,
            CreateAttendanceImportSessionTool::class,
            UploadAttendanceImportDataTool::class,
            PreviewAttendanceImportTool::class,
            CompareImportWithExistingAttendanceTool::class,
            GetAttendanceImportStatusTool::class,
            ListApproverCandidatesTool::class,
            CorrectAttendancePunchTool::class,
            RequestLeaveTool::class,
            CancelLeaveRequestTool::class,
            ListPendingApprovalsTool::class,
            GetApprovalRequestTool::class,
            ReturnRequestTool::class,
            RejectRequestTool::class,
        ],
    ];
}
