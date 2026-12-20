<?php

namespace App\Mcp\Tools\MonthlyDraft;

use App\Mcp\Support\BackendApiClient;
use App\Mcp\Tools\FlowOfficeTool;
use App\Models\FieldProvenance;
use App\Models\McpUser;
use App\Models\MonthlyAttendanceDraft;
use App\Models\MonthlyDraftStatus;
use App\UseCases\MonthlyDraft\SubmitMonthlyAttendance;
use App\UseCases\Policy\ConfirmationPolicy;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive(false)]
class ValidateMonthlyAttendanceTool extends FlowOfficeTool
{
    protected string $name = 'validate_monthly_attendance';

    protected string $description = '月次勤怠下書きを検証する。未確認のAI推定値が残っている場合はその一覧を返す。';

    public function schema(JsonSchema $schema): array
    {
        return [
            'draft_id' => $schema->integer()->required(),
        ];
    }

    public function requiredScopes(): array
    {
        return ['attendance:self:validate'];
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

        $unconfirmed = FieldProvenance::latestForEntity(FieldProvenance::ENTITY_MONTHLY_ATTENDANCE_DRAFT, $draft->id)
            ->filter(fn (FieldProvenance $provenance) => $provenance->isImportantAndUnconfirmed());

        // 未確認のAI推定値を「要確認」の理由にするかは申請時と同じ確認方針に従う(既定 direct では理由にしない)。
        $blocksByUnconfirmed = app(ConfirmationPolicy::class)->requiresConfirmedAiFields(SubmitMonthlyAttendance::OPERATION);
        $draft->status = $blocksByUnconfirmed && $unconfirmed->isNotEmpty()
            ? MonthlyDraftStatus::NEEDS_REVIEW
            : MonthlyDraftStatus::READY_TO_SUBMIT;
        $draft->save();

        return [
            'draft' => $draft->toArray(),
            'unconfirmed_fields' => $unconfirmed->pluck('field_name')->values()->all(),
        ];
    }
}
