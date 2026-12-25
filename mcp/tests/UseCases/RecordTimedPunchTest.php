<?php

namespace Tests\UseCases;

use App\UseCases\Attendance\RecordTimedPunch;
use Tests\Support\FakeBackendPort;
use Tests\TestCase;

class RecordTimedPunchTest extends TestCase
{
    public function test_the_work_date_defaults_to_the_date_part_of_the_time_as_written(): void
    {
        $backend = (new FakeBackendPort)->respond('POST /attendance-punches', ['id' => 'p-1']);

        $result = (new RecordTimedPunch($backend))->handle('clock_out', '2026-12-24T23:30:00-05:00', null);

        $this->assertSame(['work_date' => '2026-12-24', 'punch_type' => 'clock_out', 'punched_at' => '2026-12-24T23:30:00-05:00'], $backend->calls[0]['body']);
        $this->assertSame(['punch' => ['id' => 'p-1'], 'message' => RecordTimedPunch::MESSAGE], $result);
    }

    public function test_an_explicit_work_date_wins(): void
    {
        $backend = (new FakeBackendPort)->respond('POST /attendance-punches', ['id' => 'p-2']);

        (new RecordTimedPunch($backend))->handle('clock_in', '2026-12-24T00:10:00+09:00', '2026-12-23');

        $this->assertSame('2026-12-23', $backend->calls[0]['body']['work_date']);
    }
}
