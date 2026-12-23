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
class GetMyAttendanceDayTool extends FlowOfficeTool
{
    protected string $name = 'get_my_attendance_day';

    protected string $description = '指定した日付(YYYY-MM-DD)の自分の日次勤怠を取得する。';

    public function schema(JsonSchema $schema): array
    {
        return [
            'date' => $schema->string()->pattern('^\\d{4}-\\d{2}-\\d{2}$')->required(),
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
            'date' => ['required', 'string', 'regex:/^\d{4}-\d{2}-\d{2}$/'],
        ];
    }

    protected function run(Request $request, BackendApiClient $client, McpUser $user): mixed
    {
        $date = $request->get('date');
        $yearMonth = substr($date, 0, 7);
        $month = $client->get("/attendance/months/{$yearMonth}");
        $days = $month['days'] ?? [];
        foreach ($days as $day) {
            if (($day['work_date'] ?? null) === $date) {
                return $day;
            }
        }

        return ['message' => "{$date}の日次勤怠は登録されていません。", 'work_date' => $date];
    }
}
