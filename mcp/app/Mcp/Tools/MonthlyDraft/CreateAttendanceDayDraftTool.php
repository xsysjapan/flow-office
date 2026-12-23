<?php

namespace App\Mcp\Tools\MonthlyDraft;

use App\Mcp\Support\AttendanceDraftDayApplier;
use App\Mcp\Support\BackendApiClient;
use App\Mcp\Tools\FlowOfficeTool;
use App\Models\McpUser;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive(false)]
class CreateAttendanceDayDraftTool extends FlowOfficeTool
{
    protected string $name = 'create_attendance_day_draft';

    protected string $description = '月次勤怠下書きに1日分の勤務候補を追加する(内部的にはbulk_update_attendance_daysの1日版)。'.
        '結果のresults[].statusは ACCEPTED(反映済み)・REJECTED(拒否。反映されていない)・UNKNOWN_RESULT(応答がタイムアウト。反映済みの可能性があるため、再実行前に日次勤怠を確認する)・NOT_ATTEMPTED(前の日がUNKNOWN_RESULTのため未処理)。';

    public function schema(JsonSchema $schema): array
    {
        return [
            'draft_id' => $schema->integer()->required(),
            'expected_version' => $schema->integer()->required(),
            'day' => DaySchema::schema($schema)->required(),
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
            'day' => ['required', 'array'],
        ];
    }

    protected function run(Request $request, BackendApiClient $client, McpUser $user): mixed
    {
        $result = (new AttendanceDraftDayApplier)->apply(
            $client,
            $request->get('draft_id'),
            (int) $user->getKey(),
            $request->get('expected_version'),
            [$request->get('day')],
            null,
            (int) $user->getKey(),
        );

        return ['draft' => $result['draft']->toArray(), 'results' => $result['results']];
    }
}
