<?php

namespace App\Mcp\Tools\ImportSession;

use App\Mcp\Support\BackendApiClient;
use App\Mcp\Tools\FlowOfficeTool;
use App\Models\AttendanceImportSession;
use App\Models\ImportItemStatus;
use App\Models\ImportSessionStatus;
use App\Models\McpUser;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Collection;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive(false)]
class PreviewAttendanceImportTool extends FlowOfficeTool
{
    protected string $name = 'preview_attendance_import';

    protected string $description = '既存の勤怠・打刻・休暇消化・勤務予定と比較し、日別の差異を検出する(docs/26「差異検出」)。'.
        '差異計算自体はbackend/のステートレスな検証エンドポイントへ委譲し、mcp/側で重複実装しない。';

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

    /**
     * backendの機能(Feature)。このツールが呼ぶbackendルートの feature の和集合(全て必要)。
     *
     * @return string[]
     */
    public function requiredFeatures(): array
    {
        return ['attendance.entry'];
    }

    /**
     * backendの権限(Permission)の先頭(カンマ前)。このツールが呼ぶbackendルートの permission の和集合(全て必要)。
     *
     * @return string[]
     */
    public function requiredPermissions(): array
    {
        return ['attendance.read'];
    }

    protected function rules(): array
    {
        return [
            'session_id' => ['required', 'integer'],
        ];
    }

    protected function run(Request $request, BackendApiClient $client, McpUser $user): mixed
    {
        $session = AttendanceImportSession::query()->where('user_id', (int) $user->getKey())->with('items')->findOrFail($request->get('session_id'));

        $days = $session->items->map(fn ($item) => $item->proposed_data_json)->values()->all();
        $checked = $days === [] ? ['items' => [], 'missing_dates' => []] : $client->post('/attendance/import-preview', [
            'target_month' => $session->target_month,
            'days' => $days,
        ]);

        $byDate = Collection::make($checked['items'] ?? [])->keyBy('work_date');
        $blockingCount = 0;

        foreach ($session->items as $item) {
            $result = $byDate->get($item->work_date->toDateString());
            $item->existing_data_json = $result['existing'] ?? null;
            $item->differences_json = $result['differences'] ?? [];
            $item->status = ImportItemStatus::PENDING_REVIEW;
            $item->save();

            if ($item->hasBlockingDifferences()) {
                $blockingCount++;
            }
        }

        foreach ($checked['missing_dates'] ?? [] as $missingDate) {
            $item = $session->items()->create([
                'work_date' => $missingDate,
                'proposed_data_json' => ['date' => $missingDate, 'note' => 'MISSING_FROM_REPORT'],
                'differences_json' => [[
                    'code' => 'MISSING_IN_REPORT',
                    'severity' => 'warning',
                    'message' => "{$missingDate}は既存の勤怠がありますが、報告書に記載がありません。",
                ]],
                'status' => ImportItemStatus::PENDING_REVIEW,
            ]);
            $blockingCount += $item->hasBlockingDifferences() ? 1 : 0;
        }

        $session->status = ImportSessionStatus::PREVIEWED;
        $session->save();

        return $session->fresh('items')->toArray();
    }
}
