<?php

namespace App\Mcp\Tools\MonthlyDraft;

use App\Mcp\Support\BackendApiClient;
use App\Mcp\Tools\FlowOfficeTool;
use App\Models\FieldProvenance;
use App\Models\McpUser;
use App\Models\MonthlyAttendanceDraft;
use App\Models\MonthlyDraftStatus;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use RuntimeException;

#[IsDestructive]
class SubmitMonthlyAttendanceTool extends FlowOfficeTool
{
    protected string $name = 'submit_monthly_attendance';

    protected string $description = '月次勤怠を申請する。ユーザーの明示的な指示があった場合にのみ呼び出すこと'.
        '(docs/26「月次申請」。ユーザーの指示なしに呼ばない)。'.
        '未確認のAI推定値が残っている場合はmcp/側で拒否し、backend/へは送信しない。';

    public function schema(JsonSchema $schema): array
    {
        return [
            'draft_id' => $schema->integer()->required(),
            'approver_user_id' => $schema->integer()->required(),
        ];
    }

    public function requiredScopes(): array
    {
        return ['attendance:self:submit'];
    }

    protected function rules(): array
    {
        return [
            'draft_id' => ['required', 'integer'],
            'approver_user_id' => ['required', 'integer'],
        ];
    }

    protected function run(Request $request, BackendApiClient $client, McpUser $user): mixed
    {
        $draft = MonthlyAttendanceDraft::query()->where('user_id', (int) $user->getKey())->findOrFail($request->get('draft_id'));

        if ($draft->status === MonthlyDraftStatus::SUBMITTED) {
            throw new RuntimeException('この下書きは既に月次申請済みです。');
        }

        $unconfirmed = FieldProvenance::latestForEntity(FieldProvenance::ENTITY_MONTHLY_ATTENDANCE_DRAFT, $draft->id)
            ->filter(fn (FieldProvenance $provenance) => $provenance->isImportantAndUnconfirmed());

        if ($unconfirmed->isNotEmpty()) {
            throw new RuntimeException(
                'AI推定値のうちユーザー未確認の重要項目が残っているため申請できません(AI_INFERRED_VALUE_UNCONFIRMED): '
                .$unconfirmed->pluck('field_name')->implode(', ')
            );
        }

        if ($draft->status !== MonthlyDraftStatus::READY_TO_SUBMIT) {
            throw new RuntimeException('未解決の問題が残っているため申請できません。先に検証を通過させてください。');
        }

        $attendanceMonth = $client->post("/attendance/months/{$draft->target_month}/submit", [
            'approver_user_id' => $request->get('approver_user_id'),
        ]);

        $draft->status = MonthlyDraftStatus::SUBMITTED;
        $draft->submitted_at = now();
        $draft->save();

        return ['draft' => $draft->toArray(), 'attendance_month' => $attendanceMonth];
    }
}
