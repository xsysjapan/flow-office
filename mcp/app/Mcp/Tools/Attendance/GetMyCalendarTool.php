<?php

namespace App\Mcp\Tools\Attendance;

use App\Mcp\Support\BackendApiClient;
use App\Mcp\Tools\FlowOfficeTool;
use App\Models\McpUser;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Carbon;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[IsIdempotent]
class GetMyCalendarTool extends FlowOfficeTool
{
    protected string $name = 'get_my_calendar';

    protected string $description = '対象年の自分の勤務カレンダー(所定休日・法定休日等)を取得する。year は省略すると今年。';

    public function schema(JsonSchema $schema): array
    {
        return [
            'year' => $schema->string()->pattern('^\\d{4}$'),
        ];
    }

    public function requiredScopes(): array
    {
        return ['schedule:self:read'];
    }

    protected function rules(): array
    {
        return [
            'year' => ['nullable', 'string', 'regex:/^\d{4}$/'],
        ];
    }

    protected function run(Request $request, BackendApiClient $client, McpUser $user): mixed
    {
        $year = $request->get('year') ?? (string) Carbon::now()->year;
        $profile = $client->get('/auth/me');

        return $client->get('/employee-calendar-entries', [
            'user_id' => $profile['id'],
            'from' => "{$year}-01-01",
            'to' => "{$year}-12-31",
        ]);
    }
}
