<?php

namespace App\Mcp\Tools\Punch;

use App\Mcp\Support\BackendApiClient;
use App\Mcp\Support\OffsetDateTime;
use App\Mcp\Support\PunchType;
use App\Mcp\Tools\FlowOfficeTool;
use App\Models\McpUser;
use App\UseCases\Attendance\CorrectAttendancePunch;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

/**
 * 打刻の訂正(薄いアダプタ。業務の流れは App\UseCases\Attendance\CorrectAttendancePunch)。
 * 訂正後の行は時刻指定の打刻になる。訂正できるかどうかはbackendが判定する。
 */
#[IsDestructive(false)]
class CorrectAttendancePunchTool extends FlowOfficeTool
{
    protected string $name = 'correct_attendance_punch';

    protected string $description = '打刻を訂正する(UC-A013)。利用者の内容を確認してから。punch_idはget_my_attendance_eventsのid(status=activeのみ)。punched_atはオフセット必須(get_my_profile)。reasonは利用者の言葉。';

    public function schema(JsonSchema $schema): array
    {
        return [
            'punch_id' => $schema->string()->format('uuid')->required(),
            'punch_type' => $schema->string()->enum(PunchType::values())->required(),
            'punched_at' => $schema->string()->required(),
            'reason' => $schema->string()->required(),
        ];
    }

    public function requiredScopes(): array
    {
        return ['attendance:self:punch_correct'];
    }

    /**
     * backendの機能(Feature)。PUT /attendance-punches/{id} の要件。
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
            'punch_type' => ['required', Rule::in(PunchType::values())],
            'punched_at' => ['required', 'string', OffsetDateTime::rule()],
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
        return (new CorrectAttendancePunch($client))->handle(
            (string) $request->get('punch_id'),
            (string) $request->get('punch_type'),
            (string) $request->get('punched_at'),
            (string) $request->get('reason'),
        );
    }
}
