<?php

namespace App\Mcp\Tools\Clock;

use App\Mcp\Support\BackendApiClient;
use App\Mcp\Support\PunchType;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive(false)]
class StartBreakTool extends ClockPunchBase
{
    protected string $name = 'start_break';

    protected string $description = '休憩開始の打刻(UC-A002)。punched_at(オフセット必須)で時刻指定。タイムゾーンはget_my_profile。';

    protected function punchType(): string
    {
        return PunchType::BREAK_START;
    }

    protected function recordNow(BackendApiClient $client): mixed
    {
        return $client->post('/attendance/break/start');
    }
}
