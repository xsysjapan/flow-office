<?php

namespace App\Mcp\Tools\Attendance;

use App\Mcp\Support\BackendApiClient;
use App\Mcp\Tools\FlowOfficeTool;
use App\Models\McpUser;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[IsIdempotent]
class GetMyCalendarTool extends FlowOfficeTool
{
    protected string $name = 'get_my_calendar';

    protected string $description = '対象年の会社カレンダー(所定休日・法定休日等)一覧を取得する。';

    public function requiredScopes(): array
    {
        return ['schedule:self:read'];
    }

    protected function run(Request $request, BackendApiClient $client, McpUser $user): mixed
    {
        return $client->get('/work-calendars');
    }
}
