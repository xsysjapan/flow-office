<?php

namespace App\Mcp\Tools\Clock;

use App\Mcp\Support\BackendApiClient;
use App\Mcp\Support\PunchType;
use App\UseCases\Attendance\ClockIn;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive(false)]
class ClockInTool extends ClockPunchBase
{
    protected string $name = 'clock_in';

    protected string $description = '出勤の打刻(UC-A001)。punched_at(オフセット必須)で時刻指定。タイムゾーンはget_my_profile。';

    protected function punchType(): string
    {
        return PunchType::CLOCK_IN;
    }

    protected function recordNow(BackendApiClient $client): mixed
    {
        return (new ClockIn($client))->handle();
    }
}
