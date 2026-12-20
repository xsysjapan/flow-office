<?php

namespace App\UseCases\Attendance;

use App\UseCases\Ports\BackendPort;

/**
 * 出勤の打刻(UC-A001)。打刻の判定・記録はbackendが行う。
 */
class ClockIn
{
    public function __construct(private readonly BackendPort $backend) {}

    public function handle(): mixed
    {
        return $this->backend->post('/attendance/clock-in');
    }
}
