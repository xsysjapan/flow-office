<?php

namespace App\Mcp\Tools\Clock;

use App\Mcp\Support\BackendApiClient;
use App\Mcp\Support\PunchType;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive(false)]
class EndBreakTool extends ClockPunchBase
{
    protected string $name = 'end_break';

    protected string $description = '休憩終了の打刻(UC-A003)。punched_at(オフセット必須)で時刻指定。タイムゾーンはget_my_profile。';

    protected function punchType(): string
    {
        return PunchType::BREAK_END;
    }

    protected function recordNow(BackendApiClient $client): mixed
    {
        return $client->post('/attendance/break/end');
    }
}
