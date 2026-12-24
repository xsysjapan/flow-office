<?php

namespace Tests\Feature\Mcp;

use App\Mcp\Servers\FlowOfficeServer;
use App\Mcp\Tools\FlowOfficeTool;
use Laravel\Mcp\Server\Tools\ToolSearch;
use ReflectionClass;
use Tests\Support\ContractFixtures;
use Tests\TestCase;

/**
 * ツールの宣言(requiredFeatures・requiredPermissions)が、ツールが実際に呼ぶbackendルートの要件と一致することを確かめる。
 *
 * 要件の正は backend/tests/Contracts/mcp/tool_route_requirements.json(backendの各ルートの feature・permissions。
 * backend が UPDATE_CONTRACTS=1 で生成する)。宣言を、呼ぶルートの要件の和集合と照合する:
 * - features: ルートの feature(nullを除く)の和集合
 * - permissions: ルートの permissions の先頭要素(カンマ前。'attendance.update,self' は 'attendance.update')の和集合
 *
 * 下の表は各ツールの run()・ユースケース・AttendanceDraftDayApplier を読んで作った(呼ぶbackendルート)。
 * ツールを追加したら、この表にも必ず追加する(表に無い登録ツールは失敗する)。ツールがbackendを呼ばないもの
 * (mcp自身のDBだけを使うもの)は空配列で明示する。
 */
class ToolRouteRequirementsTest extends TestCase
{
    private const SERVICE_ROUTES = [
        'GET /auth/me',
        'GET /attendance/months/{yearMonth}',
        'POST /attendance/days',
        'PUT /attendance/days/{attendanceDay}',
    ];

    /**
     * 打刻4ツールは、punched_at を指定したときだけ POST /attendance-punches を呼ぶ。このルートの feature は attendance.entry だが、
     * 宣言は attendance.clock のまま(変更セット 20261224-punch-time-specified 決定7)。attendance.entry は run() で
     * /access/me を見て案内を返すため、宣言の照合からは外す(呼び出し前の実行時確認として別に検査する)。
     *
     * @var array<string, string[]>
     */
    private const FEATURES_CHECKED_IN_RUN = [
        'clock_in' => ['attendance.entry'],
        'clock_out' => ['attendance.entry'],
        'start_break' => ['attendance.entry'],
        'end_break' => ['attendance.entry'],
    ];

    /**
     * 呼ぶルートに無いが宣言する権限。get_approval_request は GET /workflow-requests/{id}(権限なし)を呼ぶが、
     * 承認者だけに見せるため approval.execute を宣言する(変更セット 20261224-mcp-approvals 決定3)。
     *
     * @var array<string, string[]>
     */
    private const PERMISSIONS_DECLARED_BEYOND_ROUTES = [
        'get_approval_request' => ['approval.execute'],
    ];

    /**
     * ツール名 => 呼ぶbackendルート(契約フィクスチャのキー)。
     *
     * @var array<string, string[]>
     */
    private const TOOL_ROUTES = [
        'get_my_profile' => ['GET /auth/me'],
        'get_my_attendance_day' => ['GET /attendance/months/{yearMonth}'],
        'get_my_attendance_month' => ['GET /attendance/months/{yearMonth}'],
        'get_my_monthly_summary' => ['GET /attendance/months/{yearMonth}'],
        'get_my_monthly_attendance_status' => ['GET /attendance/months/{yearMonth}'],
        'get_my_attendance_events' => ['GET /attendance-punches'],
        'get_my_work_schedule' => ['GET /auth/me', 'GET /employee-calendar-entries'],
        'get_my_calendar' => ['GET /auth/me', 'GET /employee-calendar-entries'],
        // 休暇の一覧は /paid-leave/requests/mine 等を呼ぶが、それらのルートは契約フィクスチャに無い。
        // 持たない機能は呼ぶ前にツールが /access/me の features で案内を返す(宣言は空。未解決論点として報告)。
        'get_my_leave_requests' => [],
        'get_my_leave_balance' => ['GET /leave/balance/mine'],
        'get_my_overview' => ['GET /me/overview'],
        'start_break' => ['POST /attendance/break/start'],
        'end_break' => ['POST /attendance/break/end'],
        'clock_in' => ['POST /attendance/clock-in', 'POST /attendance-punches'],
        'clock_out' => ['POST /attendance/clock-out', 'POST /attendance-punches'],
        'list_approver_candidates' => ['GET /users/search'],
        // 時刻指定の打刻・訂正・削除(attendance.entry・attendance.update)。
        'correct_attendance_punch' => ['PUT /attendance-punches/{attendancePunch}'],
        'delete_attendance_punch' => ['DELETE /attendance-punches/{attendancePunch}'],
        // 休暇の申請・取消は、種別により paid_leave.requests・workflow.requests を呼ぶが、宣言は空(kind別に呼ぶ前に確かめる。
        // get_my_leave_requests と同じ先例。変更セット 20261224-mcp-leave-requests 決定9)。契約フィクスチャには記録しない。
        'request_leave' => [],
        'cancel_leave_request' => [],
        // 承認(workflow.requests・approval.execute)。
        'list_pending_approvals' => ['GET /workflow-requests/to-approve'],
        'get_approval_request' => ['GET /workflow-requests/{workflowRequest}'],
        'approve_request' => ['POST /workflow-requests/{workflowRequest}/approve'],
        'return_request' => ['POST /workflow-requests/{workflowRequest}/return'],
        'reject_request' => ['POST /workflow-requests/{workflowRequest}/reject'],
        'create_attendance_day_draft' => self::SERVICE_ROUTES,
        'update_attendance_day_draft' => self::SERVICE_ROUTES,
        'bulk_update_attendance_days' => self::SERVICE_ROUTES,
        'apply_import_to_monthly_draft' => self::SERVICE_ROUTES,
        'delete_attendance_day_draft' => ['DELETE /attendance/days/{attendanceDay}'],
        'submit_monthly_attendance' => ['POST /attendance/months/{yearMonth}/submit'],
        'preview_attendance_import' => ['POST /attendance/import-preview'],
        // 以下はmcp自身のDB(下書き・取り込みセッション)だけを使い、backendを呼ばない。
        'create_monthly_attendance_draft' => [],
        'list_my_monthly_attendance_drafts' => [],
        'get_monthly_attendance_draft' => [],
        'validate_monthly_attendance' => [],
        'list_attendance_draft_fields' => [],
        'confirm_attendance_draft_field' => [],
        'cancel_monthly_attendance_submission' => [],
        'create_attendance_import_session' => [],
        'upload_attendance_import_data' => [],
        'compare_import_with_existing_attendance' => [],
        'get_attendance_import_status' => [],
    ];

    /** @return array<string, array{abilities: string[], feature: ?string, permissions: string[]}> 契約フィクスチャの要件表 */
    private function routeRequirements(): array
    {
        return json_decode(
            (string) file_get_contents(ContractFixtures::directory().'/tool_route_requirements.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
    }

    /**
     * FlowOfficeServer に登録された全ツール(直接公開と ToolSearch 配下)。LazyLoadingTest と同じく、
     * 登録リストの既定値をリフレクションで読む(テスト専用)。
     *
     * @return array<string, FlowOfficeTool> ツール名 => ツール
     */
    private function registeredTools(): array
    {
        $registered = (new ReflectionClass(FlowOfficeServer::class))->getDefaultProperties()['tools'];

        $classes = [];
        foreach ($registered as $key => $value) {
            if ($key === ToolSearch::class) {
                array_push($classes, ...$value);
            } else {
                $classes[] = $value;
            }
        }

        $tools = [];
        foreach ($classes as $class) {
            $tool = app($class);
            $tools[$tool->name()] = $tool;
        }

        return $tools;
    }

    /** @return string[] 呼ぶルート群の feature(nullを除く)の和集合(ソート済み)。実行時に確かめる feature は除く */
    private function expectedFeatures(string $tool, array $routes): array
    {
        $requirements = $this->routeRequirements();
        $features = [];
        foreach ($routes as $route) {
            $feature = $requirements[$route]['feature'] ?? null;
            if ($feature !== null) {
                $features[] = $feature;
            }
        }
        $features = array_values(array_diff(array_unique($features), self::FEATURES_CHECKED_IN_RUN[$tool] ?? []));
        sort($features);

        return $features;
    }

    /** @return string[] 呼ぶルート群の permissions の先頭要素(カンマ前)の和集合(ソート済み)。宣言だけの権限を含む */
    private function expectedPermissions(string $tool, array $routes): array
    {
        $requirements = $this->routeRequirements();
        $permissions = [];
        foreach ($routes as $route) {
            foreach ($requirements[$route]['permissions'] ?? [] as $permission) {
                $permissions[] = explode(',', $permission)[0];
            }
        }
        $permissions = array_values(array_unique([...$permissions, ...(self::PERMISSIONS_DECLARED_BEYOND_ROUTES[$tool] ?? [])]));
        sort($permissions);

        return $permissions;
    }

    public function test_every_registered_tool_is_in_the_route_table(): void
    {
        $registered = array_keys($this->registeredTools());

        $this->assertEqualsCanonicalizing(
            array_keys(self::TOOL_ROUTES),
            $registered,
            'FlowOfficeServer の登録ツールと ToolRouteRequirementsTest::TOOL_ROUTES が一致しない(表の追加・削除漏れ)',
        );
    }

    public function test_every_route_in_the_table_exists_in_the_contract_fixture(): void
    {
        $requirements = $this->routeRequirements();

        foreach (self::TOOL_ROUTES as $tool => $routes) {
            foreach ($routes as $route) {
                $this->assertArrayHasKey(
                    $route,
                    $requirements,
                    "{$tool} が呼ぶ {$route} が契約フィクスチャ tool_route_requirements.json に無い(backend側の契約を先に記録する)",
                );
            }
        }
    }

    public function test_declared_features_are_the_union_of_the_routes_features(): void
    {
        $tools = $this->registeredTools();

        foreach (self::TOOL_ROUTES as $name => $routes) {
            $declared = $tools[$name]->requiredFeatures();
            sort($declared);

            $this->assertSame(
                $this->expectedFeatures($name, $routes),
                array_values(array_unique($declared)),
                "{$name} の requiredFeatures() が、呼ぶルートの feature の和集合と一致しない",
            );
        }
    }

    public function test_declared_permissions_are_the_union_of_the_routes_permission_heads(): void
    {
        $tools = $this->registeredTools();

        foreach (self::TOOL_ROUTES as $name => $routes) {
            $declared = $tools[$name]->requiredPermissions();
            sort($declared);

            $this->assertSame(
                $this->expectedPermissions($name, $routes),
                array_values(array_unique($declared)),
                "{$name} の requiredPermissions() が、呼ぶルートの permissions(先頭要素)の和集合と一致しない",
            );
        }
    }

    public function test_a_tool_without_backend_routes_declares_no_feature_or_permission(): void
    {
        $tools = $this->registeredTools();

        foreach (self::TOOL_ROUTES as $name => $routes) {
            if ($routes !== []) {
                continue;
            }

            $this->assertSame([], $tools[$name]->requiredFeatures(), "{$name} はbackendを呼ばないのに requiredFeatures を宣言している");
            $this->assertSame([], $tools[$name]->requiredPermissions(), "{$name} はbackendを呼ばないのに requiredPermissions を宣言している");
        }
    }
}
