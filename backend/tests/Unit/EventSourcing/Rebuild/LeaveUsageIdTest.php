<?php

namespace Tests\Unit\EventSourcing\Rebuild;

use App\Domain\EventSourcing\Rebuild\LeaveUsageId;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;

class LeaveUsageIdTest extends TestCase
{
    public function test_same_inputs_give_same_uuid_and_valid_format(): void
    {
        $a = LeaveUsageId::for('paid_leave', 'req-1', 0);
        $b = LeaveUsageId::for('paid_leave', 'req-1', 0);

        $this->assertSame($a, $b);
        $this->assertTrue(Uuid::isValid($a));
    }

    public function test_kind_request_and_resubmit_count_each_change_the_id(): void
    {
        $base = LeaveUsageId::for('paid_leave', 'req-1', 0);

        $this->assertNotSame($base, LeaveUsageId::for('paid_leave', 'req-1', 1));
        $this->assertNotSame($base, LeaveUsageId::for('paid_leave', 'req-2', 0));
        $this->assertNotSame($base, LeaveUsageId::for('special_leave', 'req-1', 0));
    }

    public function test_invalid_arguments_are_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        LeaveUsageId::for('paid_leave', 'req-1', -1);
    }

    public function test_for_date_is_deterministic_and_differs_by_kind_request_and_date(): void
    {
        $base = LeaveUsageId::forDate('paid_leave', 'req-1', '2026-08-10');

        $this->assertSame($base, LeaveUsageId::forDate('paid_leave', 'req-1', '2026-08-10'));
        $this->assertNotSame($base, LeaveUsageId::forDate('paid_leave', 'req-1', '2026-08-11'));
        $this->assertNotSame($base, LeaveUsageId::forDate('paid_leave', 'req-2', '2026-08-10'));
        $this->assertNotSame($base, LeaveUsageId::forDate('special_leave', 'req-1', '2026-08-10'));
        // 旧式の再提出の回数の採番とは衝突しない。
        $this->assertNotSame($base, LeaveUsageId::for('paid_leave', 'req-1', 0));
    }

    public function test_for_date_rejects_a_non_date(): void
    {
        $this->expectException(InvalidArgumentException::class);

        LeaveUsageId::forDate('paid_leave', 'req-1', '2026-08-10 00:00:00');
    }
}
