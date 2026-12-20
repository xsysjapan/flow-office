<?php

namespace App\Mcp\Tools\MonthlyDraft;

use App\Mcp\Support\BackendApiClient;
use App\Mcp\Tools\FlowOfficeTool;
use App\Models\FieldProvenance;
use App\Models\McpUser;
use App\Models\MonthlyAttendanceDraft;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[IsIdempotent]
class ListAttendanceDraftFieldsTool extends FlowOfficeTool
{
    protected string $name = 'list_attendance_draft_fields';

    protected string $description = '月次勤怠下書きに紐づく各項目(日付・項目名・値の出所・確認状況)を一覧する。'.
        'validate_monthly_attendanceは未確認項目の名前(例: "2026-07-01:start_time")しか返さないため、'.
        'confirm_attendance_draft_fieldに渡すfield_provenance_idはこのツールで取得すること。';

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
        $draft = MonthlyAttendanceDraft::query()->where('user_id', (int) $user->getKey())->findOrFail($request->get('draft_id'));

        return FieldProvenance::latestForEntity(FieldProvenance::ENTITY_MONTHLY_ATTENDANCE_DRAFT, $draft->id)
            ->sortBy('field_name')
            ->values()
            ->toArray();
    }
}
