<?php

namespace App\Mcp\Tools\Clock;

use App\Mcp\Support\BackendApiClient;
use App\Mcp\Support\PunchType;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive(false)]
class ClockOutTool extends ClockPunchBase
{
    protected string $name = 'clock_out';

    protected string $description = '退勤の打刻(UC-A004)。punched_at(オフセット必須)で時刻指定。タイムゾーンはget_my_profile。';

    protected function punchType(): string
    {
        return PunchType::CLOCK_OUT;
    }

    protected function recordNow(BackendApiClient $client): mixed
    {
        return $client->post('/attendance/clock-out');
    }
}
