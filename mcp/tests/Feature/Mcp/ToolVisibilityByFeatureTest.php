<?php

namespace Tests\Feature\Mcp;

use App\Mcp\Tools\FlowOfficeTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CallsMcpTools;
use Tests\Concerns\FakesBackend;
use Tests\TestCase;

/**
 * backendの現在のFeature・Permission(`/access/me`)によるツールの出し分け(shouldRegister)が、ツールの宣言
 * (requiredFeatures・requiredPermissions)どおりになること。
 *
 * 旧実装はスコープ名から機能を推定していたため、entryだけを持つ利用者に月次読み取りツールを見せ、呼び出しの403で
 * 連携が失効していた。宣言だけで判定すれば、backendが403を返す前に一覧から外れる。
 */
class ToolVisibilityByFeatureTest extends TestCase
{
    use CallsMcpTools, FakesBackend, RefreshDatabase;

    private const ALL_PERMISSIONS = ['attendance.read', 'attendance.update'];

    /**
     * 一覧に出るツール名(直接公開 tools/list と遅延 search_tools の和)を、/access/me の features・permissions で得る。
     * 許可範囲(token_scopes)は全スコープを与え、機能・権限だけで出し分けを見る。
     *
     * @param  string[]  $features
     * @param  string[]  $permissions
     * @return string[]
     */
    private function visibleTools(array $features, array $permissions = self::ALL_PERMISSIONS): array
    {
        // 同じテスト内で利用者を替えて呼ぶため、前の利用者の /access/me を持つ連携(スコープ付きのBackendSession)を捨てる。
        app()->forgetScopedInstances();
        $this->fakeAccess(features: $features, permissions: $permissions);
        $this->actingAsLinkedUser(array_keys(config('mcp.scopes')));

        return [
            ...$this->directToolNames(),
            ...array_column($this->searchTools(''), 'name'),
        ];
    }

    /** @return string[] App\Mcp\Tools 配下の全ツールクラス */
    private function allToolClasses(): array
    {
        $classes = [];
        foreach (glob(app_path('Mcp/Tools/*/*Tool.php')) as $file) {
            $class = 'App\\Mcp\\Tools\\'.basename(dirname($file)).'\\'.basename($file, '.php');
            if (is_subclass_of($class, FlowOfficeTool::class)) {
                $classes[] = $class;
            }
        }

        return $classes;
    }

    public function test_a_timesheet_only_user_sees_the_monthly_tools_and_not_the_entry_or_clock_tools(): void
    {
        $visible = $this->visibleTools(['attendance', 'attendance.timesheet']);

        foreach (['get_my_attendance_day', 'get_my_attendance_month', 'get_my_monthly_summary', 'get_my_monthly_attendance_status', 'submit_monthly_attendance'] as $name) {
            $this->assertContains($name, $visible, $name);
        }
        foreach (['get_my_attendance_events', 'clock_in', 'create_attendance_day_draft', 'delete_attendance_day_draft', 'preview_attendance_import'] as $name) {
            $this->assertNotContains($name, $visible, $name);
        }
    }

    public function test_an_entry_only_user_sees_the_entry_tools_and_not_the_monthly_read_or_submit(): void
    {
        $visible = $this->visibleTools(['attendance', 'attendance.entry']);

        foreach (['get_my_attendance_events', 'delete_attendance_day_draft', 'preview_attendance_import'] as $name) {
            $this->assertContains($name, $visible, $name);
        }
        foreach (['get_my_attendance_day', 'get_my_attendance_month', 'get_my_monthly_summary', 'get_my_monthly_attendance_status', 'submit_monthly_attendance', 'create_attendance_day_draft', 'clock_in'] as $name) {
            $this->assertNotContains($name, $visible, $name);
        }
    }

    public function test_a_clock_only_user_sees_the_clock_tools_only_among_the_attendance_tools(): void
    {
        $visible = $this->visibleTools(['attendance', 'attendance.clock']);

        foreach (['clock_in', 'clock_out', 'start_break', 'end_break'] as $name) {
            $this->assertContains($name, $visible, $name);
        }
        foreach (['get_my_attendance_day', 'get_my_attendance_events', 'create_attendance_day_draft', 'delete_attendance_day_draft', 'submit_monthly_attendance', 'preview_attendance_import'] as $name) {
            $this->assertNotContains($name, $visible, $name);
        }
    }

    public function test_the_permission_is_checked_as_well_as_the_feature(): void
    {
        // 機能は全て持つが、更新の権限(attendance.update)が無い。打刻・月次提出・下書きの書き込みは出さず、読み取りは出す。
        $visible = $this->visibleTools(['attendance', 'attendance.clock', 'attendance.entry', 'attendance.timesheet'], ['attendance.read']);

        $this->assertContains('get_my_attendance_month', $visible);
        $this->assertContains('get_my_attendance_events', $visible);
        foreach (['clock_in', 'submit_monthly_attendance', 'create_attendance_day_draft', 'delete_attendance_day_draft'] as $name) {
            $this->assertNotContains($name, $visible, $name);
        }
    }

    public function test_every_tool_is_visible_exactly_when_its_declared_features_and_permissions_are_granted(): void
    {
        $personas = [
            [['attendance', 'attendance.timesheet'], self::ALL_PERMISSIONS],
            [['attendance', 'attendance.entry'], self::ALL_PERMISSIONS],
            [['attendance', 'attendance.clock'], self::ALL_PERMISSIONS],
            [['attendance', 'attendance.clock', 'attendance.entry', 'attendance.timesheet'], ['attendance.read']],
        ];

        foreach ($personas as [$features, $permissions]) {
            $visible = $this->visibleTools($features, $permissions);

            foreach ($this->allToolClasses() as $class) {
                /** @var FlowOfficeTool $tool */
                $tool = app($class);
                $expected = array_diff($tool->requiredFeatures(), $features) === []
                    && array_diff($tool->requiredPermissions(), $permissions) === [];

                $this->assertSame(
                    $expected,
                    in_array($tool->name(), $visible, true),
                    $tool->name().' の出し分けが宣言(features: '.implode(',', $tool->requiredFeatures()).'; permissions: '.implode(',', $tool->requiredPermissions()).')と一致しない。利用者の features: '.implode(',', $features).'; permissions: '.implode(',', $permissions),
                );
            }
        }
    }
}
