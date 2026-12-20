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
class ListMyMonthlyAttendanceDraftsTool extends FlowOfficeTool
{
    protected string $name = 'list_my_monthly_attendance_drafts';

    protected string $description = '自分の月次勤怠下書きを一覧する(新しい順)。';

    public function requiredScopes(): array
    {
        return ['attendance:self:read'];
    }

    protected function run(Request $request, BackendApiClient $client, McpUser $user): mixed
    {
        return MonthlyAttendanceDraft::query()
            ->where('user_id', (int) $user->getKey())
            ->orderByDesc('id')
            ->get()
            ->toArray();
    }
}
