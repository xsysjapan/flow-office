<?php

namespace App\Mcp\Tools\ImportSession;

use App\Mcp\Support\BackendApiClient;
use App\Mcp\Tools\FlowOfficeTool;
use App\Models\AttendanceImportSession;
use App\Models\ImportSessionStatus;
use App\Models\McpUser;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive(false)]
class CreateAttendanceImportSessionTool extends FlowOfficeTool
{
    protected string $name = 'create_attendance_import_session';

    protected string $description = '作業報告書インポートセッションを作成する(docs/26 UC-R001手順3)。'.
        'mcp/自身のDBに保持し、backend/には書き込まない。';

    public function schema(JsonSchema $schema): array
    {
        return [
            'target_month' => $schema->string()->pattern('^\\d{4}-\\d{2}$')->required(),
            'source_file_name' => $schema->string(),
            'source_file_hash' => $schema->string(),
        ];
    }

    public function requiredScopes(): array
    {
        return ['report:self:import'];
    }

    protected function rules(): array
    {
        return [
            'target_month' => ['required', 'string', 'regex:/^\d{4}-\d{2}$/'],
            'source_file_name' => ['nullable', 'string'],
            'source_file_hash' => ['nullable', 'string'],
        ];
    }

    protected function run(Request $request, BackendApiClient $client, McpUser $user): mixed
    {
        return AttendanceImportSession::query()->create([
            'user_id' => (int) $user->getKey(),
            'target_month' => $request->get('target_month'),
            'status' => ImportSessionStatus::CREATED,
            'source_type' => 'work_report',
            'source_file_name' => $request->get('source_file_name'),
            'source_file_hash' => $request->get('source_file_hash'),
            'client_type' => 'ai_application',
        ])->toArray();
    }
}
