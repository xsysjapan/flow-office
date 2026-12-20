<?php

namespace App\Mcp\Tools\Clock;

use App\Mcp\Support\BackendApiClient;
use App\Mcp\Tools\FlowOfficeTool;
use App\Models\McpUser;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive(false)]
class ClockInTool extends FlowOfficeTool
{
    protected string $name = 'clock_in';

    protected string $description = '出勤の打刻を行う(UC-A001)。';

    public function requiredScopes(): array
    {
        return ['attendance:self:clock'];
    }

    protected function run(Request $request, BackendApiClient $client, McpUser $user): mixed
    {
        return $client->post('/attendance/clock-in');
    }
}
