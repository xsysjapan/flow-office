<?php

namespace App\Mcp\Tools\Clock;

use App\Mcp\Support\BackendApiClient;
use App\Mcp\Tools\FlowOfficeTool;
use App\Models\McpUser;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive(false)]
class ClockOutTool extends FlowOfficeTool
{
    protected string $name = 'clock_out';

    protected string $description = '退勤の打刻を行う(UC-A004)。';

    public function requiredScopes(): array
    {
        return ['attendance:self:clock'];
    }

    protected function run(Request $request, BackendApiClient $client, McpUser $user): mixed
    {
        return $client->post('/attendance/clock-out');
    }
}
