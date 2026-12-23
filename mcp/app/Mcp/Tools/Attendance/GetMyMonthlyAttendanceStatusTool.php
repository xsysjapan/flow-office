<?php

namespace App\Mcp\Tools\Attendance;

use App\Mcp\Support\BackendApiClient;
use App\Mcp\Tools\FlowOfficeTool;
use App\Models\McpUser;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[IsIdempotent]
class GetMyMonthlyAttendanceStatusTool extends FlowOfficeTool
{
    protected string $name = 'get_my_monthly_attendance_status';

    protected string $description = '指定した年月の月次勤怠の状態(未提出/提出済み/差戻し/承認済み/締め済み)を取得する。';

    public function schema(JsonSchema $schema): array
    {
        return [
            'year_month' => $schema->string()->pattern('^\\d{4}-\\d{2}$')->required(),
        ];
    }

    public function requiredScopes(): array
    {
        return ['attendance:self:read'];
    }

    /**
     * backendの機能(Feature)。このツールが呼ぶbackendルートの feature の和集合(全て必要)。
     *
     * @return string[]
     */
    public function requiredFeatures(): array
    {
        return ['attendance.timesheet'];
    }

    /**
     * backendの権限(Permission)の先頭(カンマ前)。このツールが呼ぶbackendルートの permission の和集合(全て必要)。
     *
     * @return string[]
     */
    public function requiredPermissions(): array
    {
        return ['attendance.read'];
    }

    protected function rules(): array
    {
        return [
            'year_month' => ['required', 'string', 'regex:/^\d{4}-\d{2}$/'],
        ];
    }

    protected function run(Request $request, BackendApiClient $client, McpUser $user): mixed
    {
        $yearMonth = $request->get('year_month');
        $month = $client->get("/attendance/months/{$yearMonth}");

        return ['year_month' => $yearMonth, 'status' => $month['status'] ?? 'not_submitted'];
    }
}
