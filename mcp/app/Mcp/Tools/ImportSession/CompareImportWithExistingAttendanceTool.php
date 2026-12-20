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
class CompareImportWithExistingAttendanceTool extends FlowOfficeTool
{
    protected string $name = 'compare_import_with_existing_attendance';

    protected string $description = 'インポートセッションの現在の差異検出結果(既存勤怠との比較)を取得する。'.
        'preview_attendance_importを実行済みであることが前提。';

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
