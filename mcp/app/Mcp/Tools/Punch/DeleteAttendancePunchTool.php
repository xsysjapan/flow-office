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

    protected string $description = '打刻を削除する(UC-A014)。利用者の指示時のみ。punch_idはget_my_attendance_eventsのid(active)。reasonは利用者が言った場合だけ、利用者の言葉で入れる。AIが推測・作文して入れない。言われていなければ省略する。';

    public function schema(JsonSchema $schema): array
    {
        return [
            'punch_id' => $schema->string()->format('uuid')->required(),
            'reason' => $schema->string(),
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
            'reason' => ['nullable', 'string'],
        ];
    }

    protected function messages(): array
    {
        return [
            'punch_id.uuid' => 'punch_idが不正です。get_my_attendance_eventsのidを指定してください',
        ];
    }

    /** 空文字の reason は未指定(null)として扱う(送らない)。 */
    protected function normalizeInput(array $input): array
    {
        if (($input['reason'] ?? null) === '') {
            $input['reason'] = null;
        }

        return $input;
    }

    protected function run(Request $request, BackendApiClient $client, McpUser $user): mixed
    {
        $reason = $request->get('reason');

        return (new DeleteAttendancePunch($client))->handle(
            (string) $request->get('punch_id'),
            $reason === null ? null : (string) $reason,
        );
    }
}
