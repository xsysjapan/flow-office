<?php

namespace App\Mcp\Tools\MonthlyDraft;

use App\Mcp\Support\BackendApiClient;
use App\Mcp\Tools\FlowOfficeTool;
use App\Models\McpUser;
use App\Models\MonthlyAttendanceDraft;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[IsIdempotent]
class GetMonthlyAttendanceDraftTool extends FlowOfficeTool
{
    protected string $name = 'get_monthly_attendance_draft';

    protected string $description = '月次勤怠下書きを取得する。';

    public function schema(JsonSchema $schema): array
    {
        return [
            'draft_id' => $schema->integer()->required(),
        ];
    }

    public function requiredScopes(): array
    {
        return ['attendance:self:read'];
    }

    protected function rules(): array
    {
        return [
            'draft_id' => ['required', 'integer'],
        ];
    }

    protected function run(Request $request, BackendApiClient $client, McpUser $user): mixed
    {
        return MonthlyAttendanceDraft::query()
            ->where('user_id', (int) $user->getKey())
            ->findOrFail($request->get('draft_id'))
            ->toArray();
    }
}
