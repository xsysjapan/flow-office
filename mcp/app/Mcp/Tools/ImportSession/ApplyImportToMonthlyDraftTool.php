<?php

namespace App\Mcp\Tools\ImportSession;

use App\Mcp\Support\AttendanceDraftDayApplier;
use App\Mcp\Support\BackendApiClient;
use App\Mcp\Tools\FlowOfficeTool;
use App\Models\AttendanceImportSession;
use App\Models\FieldSourceType;
use App\Models\ImportItemStatus;
use App\Models\ImportSessionStatus;
use App\Models\McpUser;
use App\Models\MonthlyAttendanceDraft;
use App\Models\MonthlyDraftStatus;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use RuntimeException;

#[IsDestructive]
class ApplyImportToMonthlyDraftTool extends FlowOfficeTool
{
    protected string $name = 'apply_import_to_monthly_draft';

    protected string $description = '差異のない日を一括で月次勤怠下書きへ反映する。差異のある日も反映されるが、'.
        'ユーザー未確認のAI推定値として残る(docs/26「不明点の確認」)。'.
        '反映は下書き段階のbackend/呼び出し(日次編集API)としてのみ行われ、正式申請ではない。'.
        '結果のresults[].statusは ACCEPTED・REJECTED・UNKNOWN_RESULT(応答がタイムアウト。反映済みの可能性があるため、再実行前に日次勤怠を確認する)・NOT_ATTEMPTED(前の日がUNKNOWN_RESULTのため未処理)。';

    public function schema(JsonSchema $schema): array
    {
        return [
            'session_id' => $schema->integer()->required(),
            'draft_id' => $schema->integer(),
        ];
    }

    public function requiredScopes(): array
    {
        // 反映はAttendanceDraftDayApplierで backend の月(GET)と日次(POST/PUT)を呼ぶため、両方も必要。
        return ['report:self:import', 'attendance:self:read', 'attendance:self:update'];
    }

    /**
     * backendの機能(Feature)。このツールが呼ぶbackendルートの feature の和集合(全て必要)。
     *
     * @return string[]
     */
    public function requiredFeatures(): array
    {
        return ['attendance.timesheet', 'attendance.entry'];
    }

    /**
     * backendの権限(Permission)の先頭(カンマ前)。このツールが呼ぶbackendルートの permission の和集合(全て必要)。
     *
     * @return string[]
     */
    public function requiredPermissions(): array
    {
        return ['attendance.read', 'attendance.update'];
    }

    protected function rules(): array
    {
        return [
            'session_id' => ['required', 'integer'],
            'draft_id' => ['nullable', 'integer'],
        ];
    }

    protected function run(Request $request, BackendApiClient $client, McpUser $user): mixed
    {
        $mcpUserId = (int) $user->getKey();
        $session = AttendanceImportSession::query()->where('user_id', $mcpUserId)->with('items')->findOrFail($request->get('session_id'));

        if ($session->status !== ImportSessionStatus::PREVIEWED) {
            throw new RuntimeException('先にpreview_attendance_importで差異検出を行ってください。');
        }

        if ($request->get('draft_id') !== null) {
            $draft = MonthlyAttendanceDraft::query()->where('user_id', $mcpUserId)->findOrFail($request->get('draft_id'));
        } else {
            $draft = MonthlyAttendanceDraft::query()->create([
                'user_id' => $mcpUserId,
                'target_month' => $session->target_month,
                'status' => MonthlyDraftStatus::DRAFT,
                'version' => 1,
                'source_type' => FieldSourceType::SOURCE_DOCUMENT,
                'source_reference' => (string) $session->id,
                'created_by_user_id' => $mcpUserId,
            ]);
        }

        $days = [];
        foreach ($session->items as $item) {
            if ($item->status === ImportItemStatus::EXCLUDED || ($item->proposed_data_json['note'] ?? null) === 'MISSING_FROM_REPORT') {
                continue;
            }
            if (($item->proposed_data_json['startTime'] ?? null) === null) {
                continue;
            }

            $days[] = [
                ...$item->proposed_data_json,
                'source' => $item->hasAnyDifferences() ? FieldSourceType::AI_INFERRED : FieldSourceType::USER_CONFIRMED,
            ];
            $item->status = ImportItemStatus::CONFIRMED;
            $item->save();
        }

        $results = [];
        if ($days !== []) {
            $applier = new AttendanceDraftDayApplier;
            $update = $applier->apply($client, $draft->id, $mcpUserId, $draft->version, $days, null, $mcpUserId);
            $draft = $update['draft'];
            $results = $update['results'];
        }

        $session->status = ImportSessionStatus::APPLIED;
        $session->monthly_attendance_draft_id = $draft->id;
        $session->save();

        return [
            'session' => $session->toArray(),
            'draft' => $draft->toArray(),
            'results' => $results,
        ];
    }
}
