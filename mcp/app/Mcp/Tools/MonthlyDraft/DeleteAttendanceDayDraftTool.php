<?php

namespace App\Mcp\Tools\MonthlyDraft;

use App\Mcp\Support\BackendApiClient;
use App\Mcp\Tools\FlowOfficeTool;
use App\Models\McpUser;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive]
class DeleteAttendanceDayDraftTool extends FlowOfficeTool
{
    protected string $name = 'delete_attendance_day_draft';

    protected string $description = '確定済みの日次勤怠(attendance_days)を削除する(UC-A015)。attendance_day_id は日次勤怠のID(UUID)。'.
        '月次下書き固有の削除APIはbackendに未実装のため、既存の日次勤怠削除エンドポイントを呼び出す。';

    public function schema(JsonSchema $schema): array
    {
        return [
            'attendance_day_id' => $schema->string()->required(),
            'reason' => $schema->string()->required(),
        ];
    }

    public function requiredScopes(): array
    {
        return ['attendance:self:update'];
    }

    /**
     * backendの機能(Feature)。このツールが呼ぶbackendルートの feature の和集合(全て必要)。
     *
     * @return string[]
     */
    public function requiredFeatures(): array
    {
        return ['attendance.entry'];
    }

    /**
     * backendの権限(Permission)の先頭(カンマ前)。このツールが呼ぶbackendルートの permission の和集合(全て必要)。
     *
     * @return string[]
     */
    public function requiredPermissions(): array
    {
        return ['attendance.update'];
    }

    protected function rules(): array
    {
        return [
            'attendance_day_id' => ['required', 'uuid'],
            'reason' => ['required', 'string'],
        ];
    }

    protected function run(Request $request, BackendApiClient $client, McpUser $user): mixed
    {
        return $client->delete("/attendance/days/{$request->get('attendance_day_id')}", [
            'reason' => $request->get('reason'),
        ]);
    }
}
