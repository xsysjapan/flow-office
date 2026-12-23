<?php

namespace App\Mcp\Tools\Clock;

use App\Mcp\Support\BackendApiClient;
use App\Mcp\Tools\FlowOfficeTool;
use App\Models\McpUser;
use App\UseCases\Attendance\ClockIn;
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

    /**
     * backendの機能(Feature)。このツールが呼ぶbackendルートの feature の和集合(全て必要)。
     *
     * @return string[]
     */
    public function requiredFeatures(): array
    {
        return ['attendance.clock'];
    }

    /**
     * backendの権限(Permission)の先頭(カンマ前)。このツールが呼ぶbackendルートの permission の和集合(全て必要)。
     *
     * @return string[]
     */
    public function requiredPermissions(): array
    {
        return ['attendance.update'];
    }

    protected function run(Request $request, BackendApiClient $client, McpUser $user): mixed
    {
        return (new ClockIn($client))->handle();
    }
}
