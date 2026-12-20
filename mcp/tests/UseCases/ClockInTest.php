<?php

namespace Tests\UseCases;

use App\UseCases\Attendance\ClockIn;
use Tests\Support\FakeBackendPort;
use Tests\TestCase;

class ClockInTest extends TestCase
{
    public function test_posts_a_clock_in_to_the_backend_and_returns_its_response(): void
    {
        $backend = (new FakeBackendPort)->respond('POST /attendance/clock-in', ['id' => 7, 'type' => 'clock_in']);

        $result = (new ClockIn($backend))->handle();

        $this->assertSame([[
            'method' => 'POST', 'path' => '/attendance/clock-in', 'query' => [], 'body' => [],
        ]], $backend->calls);
        $this->assertSame(['id' => 7, 'type' => 'clock_in'], $result);
    }
}
