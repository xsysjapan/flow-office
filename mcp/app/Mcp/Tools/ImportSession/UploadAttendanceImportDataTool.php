<?php

namespace App\Mcp\Tools\ImportSession;

use App\Mcp\Support\BackendApiClient;
use App\Mcp\Tools\FlowOfficeTool;
use App\Models\AttendanceImportSession;
use App\Models\ImportItemStatus;
use App\Models\ImportSessionStatus;
use App\Models\McpUser;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use RuntimeException;

#[IsDestructive(false)]
class UploadAttendanceImportDataTool extends FlowOfficeTool
{
    protected string $name = 'upload_attendance_import_data';

    protected string $description = 'Claudeが作業報告書から抽出した日別勤務候補(構造化データ)をインポートセッションへ送信する'.
        '(docs/26 UC-R001手順4)。ファイルそのものは送らない。mcp/自身のDBに保持する。';

    public function schema(JsonSchema $schema): array
    {
        return [
            'session_id' => $schema->integer()->required(),
            'days' => $schema->array()->items($schema->object())->required(),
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
            'days' => ['required', 'array'],
        ];
    }

    protected function run(Request $request, BackendApiClient $client, McpUser $user): mixed
    {
        $session = AttendanceImportSession::query()->where('user_id', (int) $user->getKey())->findOrFail($request->get('session_id'));

        if ($session->status !== ImportSessionStatus::CREATED) {
            throw new RuntimeException('このインポートセッションは既にデータを受け付け済みです。');
        }

        foreach ($request->get('days') as $day) {
            $session->items()->create([
                'work_date' => $day['date'],
                'proposed_data_json' => $day,
                'confidence' => $day['confidence'] ?? null,
                'status' => ImportItemStatus::PENDING_REVIEW,
                'source_reference_json' => $day['sourceReferences'] ?? null,
            ]);
        }

        $session->status = ImportSessionStatus::PREVIEWING;
        $session->save();

        return $session->load('items')->toArray();
    }
}
