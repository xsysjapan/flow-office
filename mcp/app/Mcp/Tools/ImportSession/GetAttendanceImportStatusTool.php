<?php

namespace App\Mcp\Tools\ImportSession;

use App\Mcp\Support\BackendApiClient;
use App\Mcp\Tools\FlowOfficeTool;
use App\Models\AttendanceImportSession;
use App\Models\McpUser;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[IsIdempotent]
class GetAttendanceImportStatusTool extends FlowOfficeTool
{
    protected string $name = 'get_attendance_import_status';

    protected string $description = 'インポートセッションの状態・明細を取得する。';

    public function schema(JsonSchema $schema): array
    {
        return [
            'session_id' => $schema->integer()->required(),
        ];
    }

    public function requiredScopes(): array
    {
        return ['report:self:import'];
    }

    protected function rules(): array
    {
        return [
            'session_id' => ['required', 'integer'],
        ];
    }

    protected function run(Request $request, BackendApiClient $client, McpUser $user): mixed
    {
        return AttendanceImportSession::query()
            ->where('user_id', (int) $user->getKey())
            ->with('items')
            ->findOrFail($request->get('session_id'))
            ->toArray();
    }
}
