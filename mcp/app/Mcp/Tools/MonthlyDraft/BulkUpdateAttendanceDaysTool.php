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
        '楽観ロック(expected_version)・冪等性(idempotency_key)に対応する。';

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

        $rejected = Collection::make($result['results'])->contains(fn ($r) => $r['status'] === 'REJECTED');

        return [
            'status' => $rejected ? 'PARTIALLY_ACCEPTED' : 'ACCEPTED',
            'draft' => $result['draft']->toArray(),
            'results' => $result['results'],
        ];
    }
}
