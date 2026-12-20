<?php

namespace App\Mcp\Tools\MonthlyDraft;

use App\Mcp\Support\BackendApiClient;
use App\Mcp\Tools\FlowOfficeTool;
use App\Models\FieldProvenance;
use App\Models\McpUser;
use App\Models\MonthlyAttendanceDraft;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive(false)]
class ConfirmAttendanceDraftFieldTool extends FlowOfficeTool
{
    protected string $name = 'confirm_attendance_draft_field';

    protected string $description = '月次勤怠下書きのAI推定値をユーザーが確認したことを記録する。field_provenance_idは'.
        'list_attendance_draft_fieldsで取得したidを使うこと。ユーザー自身がその値の内容を確認・'.
        '了承した場合にのみ呼び出すこと(AIが自己判断で確定させない、docs/03-architecture.md 3.7)。';

    public function schema(JsonSchema $schema): array
    {
        return [
            'draft_id' => $schema->integer()->required(),
            'field_provenance_id' => $schema->integer()->required(),
        ];
    }

    public function requiredScopes(): array
    {
        return ['attendance:self:update'];
    }

    protected function rules(): array
    {
        return [
            'draft_id' => ['required', 'integer'],
            'field_provenance_id' => ['required', 'integer'],
        ];
    }

    protected function run(Request $request, BackendApiClient $client, McpUser $user): mixed
    {
        $mcpUserId = (int) $user->getKey();
        $draft = MonthlyAttendanceDraft::query()->where('user_id', $mcpUserId)->findOrFail($request->get('draft_id'));
        $provenance = FieldProvenance::query()->findOrFail($request->get('field_provenance_id'));

        abort_unless(
            $provenance->entity_type === FieldProvenance::ENTITY_MONTHLY_ATTENDANCE_DRAFT
                && $provenance->entity_id === $draft->id,
            404,
            'この下書きに属さない項目です。',
        );

        $provenance->confirmed_at = now();
        $provenance->confirmed_by_user_id = $mcpUserId;
        $provenance->save();

        return [
            'field_name' => $provenance->field_name,
            'confirmed_at' => $provenance->confirmed_at?->toIso8601String(),
        ];
    }
}
