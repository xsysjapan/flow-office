<?php

namespace App\Mcp\Tools\MonthlyDraft;

use App\Mcp\Support\BackendApiClient;
use App\Mcp\Tools\FlowOfficeTool;
use App\Models\McpUser;
use App\Models\MonthlyAttendanceDraft;
use App\Models\MonthlyDraftStatus;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive(false)]
class CreateMonthlyAttendanceDraftTool extends FlowOfficeTool
{
    protected string $name = 'create_monthly_attendance_draft';

    protected string $description = '対象年月の月次勤怠下書きを新規作成する。mcp/自身のDBに保持し、backend/には書き込まない。';

    public function schema(JsonSchema $schema): array
    {
        return [
            'target_month' => $schema->string()->pattern('^\\d{4}-\\d{2}$')->required(),
            'source_type' => $schema->string(),
            'source_reference' => $schema->string(),
        ];
    }

    public function requiredScopes(): array
    {
        return ['attendance:self:draft'];
    }

    protected function rules(): array
    {
        return [
            'target_month' => ['required', 'string', 'regex:/^\d{4}-\d{2}$/'],
            'source_type' => ['nullable', 'string'],
            'source_reference' => ['nullable', 'string'],
        ];
    }

    protected function run(Request $request, BackendApiClient $client, McpUser $user): mixed
    {
        return MonthlyAttendanceDraft::query()->create([
            'user_id' => (int) $user->getKey(),
            'target_month' => $request->get('target_month'),
            'status' => MonthlyDraftStatus::DRAFT,
            'version' => 1,
            'source_type' => $request->get('source_type'),
            'source_reference' => $request->get('source_reference'),
            'created_by_user_id' => (int) $user->getKey(),
        ])->toArray();
    }
}
