<?php

namespace App\Mcp\Tools\Punch;

use App\Mcp\Support\BackendApiClient;
use App\Mcp\Tools\FlowOfficeTool;
use App\Models\McpUser;
use App\UseCases\Attendance\DeleteAttendancePunch;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

/**
 * 打刻の削除(薄いアダプタ。業務の流れは App\UseCases\Attendance\DeleteAttendancePunch)。破壊的操作のため直接公開する。
 */
#[IsDestructive]
class DeleteAttendancePunchTool extends FlowOfficeTool
{
    protected string $name = 'delete_attendance_punch';

    protected string $description = '打刻を削除する(UC-A014)。利用者の指示時のみ。punch_idはget_my_attendance_eventsのid(active)。';

    public function schema(JsonSchema $schema): array
    {
        return [
            'punch_id' => $schema->string()->format('uuid')->required(),
            'reason' => $schema->string()->required(),
        ];
    }

    public function requiredScopes(): array
    {
        return ['attendance:self:punch_correct'];
    }

    /**
     * backendの機能(Feature)。DELETE /attendance-punches/{id} の要件。
     *
     * @return string[]
     */
    public function requiredFeatures(): array
    {
        return ['attendance.entry'];
    }

    /**
     * backendの権限(Permission)の先頭(カンマ前)。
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
            'punch_id' => ['required', 'uuid'],
            'reason' => ['required', 'string'],
        ];
    }

    protected function messages(): array
    {
        return [
            'punch_id.uuid' => 'punch_idが不正です。get_my_attendance_eventsのidを指定してください',
        ];
    }

    protected function run(Request $request, BackendApiClient $client, McpUser $user): mixed
    {
        return (new DeleteAttendancePunch($client))->handle((string) $request->get('punch_id'), (string) $request->get('reason'));
    }
}
