<?php

namespace App\Mcp\Tools\MonthlyDraft;

use App\Mcp\Support\AttendanceDraftDayApplier;
use App\Mcp\Support\BackendApiClient;
use App\Mcp\Tools\FlowOfficeTool;
use App\Models\McpUser;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Collection;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive(false)]
class BulkUpdateAttendanceDaysTool extends FlowOfficeTool
{
    protected string $name = 'bulk_update_attendance_days';

    protected string $description = '月次勤怠下書きへ複数日分の勤務候補をまとめて反映する(docs/26「一括更新API」)。'.
        '楽観ロック(expected_version)・冪等性(idempotency_key)に対応する。'.
        '結果のresults[].statusは ACCEPTED(反映済み)・REJECTED(拒否。反映されていない)・UNKNOWN_RESULT(応答がタイムアウト。反映済みの可能性があるため、再実行前に日次勤怠を確認する)・NOT_ATTEMPTED(前の日がUNKNOWN_RESULTのため未処理)。';

    public function schema(JsonSchema $schema): array
    {
        return [
            'draft_id' => $schema->integer()->required(),
            'expected_version' => $schema->integer()->required(),
            'days' => $schema->array()->items(DaySchema::schema($schema))->required(),
            'idempotency_key' => $schema->string(),
        ];
    }

    public function requiredScopes(): array
    {
        // AttendanceDraftDayApplier が backend の月(GET)と日次(POST/PUT)を呼ぶため両方が必要。
        return ['attendance:self:read', 'attendance:self:update'];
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
            'draft_id' => ['required', 'integer'],
            'expected_version' => ['required', 'integer'],
            'days' => ['required', 'array'],
            'idempotency_key' => ['nullable', 'string'],
        ];
    }

    protected function run(Request $request, BackendApiClient $client, McpUser $user): mixed
    {
        $result = (new AttendanceDraftDayApplier)->apply(
            $client,
            $request->get('draft_id'),
            (int) $user->getKey(),
            $request->get('expected_version'),
            $request->get('days'),
            $request->get('idempotency_key'),
            (int) $user->getKey(),
        );

        // ACCEPTED以外(REJECTED・UNKNOWN_RESULT・NOT_ATTEMPTED)が1日でもあれば部分的な反映。
        $allAccepted = Collection::make($result['results'])->every(fn ($r) => $r['status'] === 'ACCEPTED');

        return [
            'status' => $allAccepted ? 'ACCEPTED' : 'PARTIALLY_ACCEPTED',
            'draft' => $result['draft']->toArray(),
            'results' => $result['results'],
        ];
    }
}
