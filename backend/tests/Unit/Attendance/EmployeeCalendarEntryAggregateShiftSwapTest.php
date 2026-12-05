<?php

namespace Tests\Unit\Attendance;

use App\Domain\Attendance\Aggregates\EmployeeCalendarEntryAggregate;
use PHPUnit\Framework\TestCase;

/**
 * 振替休日の入れ替えの冪等性(変更セット20261205-month-submit-guard-and-shiftswap-reactor 論点6)。
 * 同じ申請IDの再適用は何もしない(エラーにもしない)。申請IDの無い割当・別の申請IDは通常どおり記録される。
 */
class EmployeeCalendarEntryAggregateShiftSwapTest extends TestCase
{
    private function assign(EmployeeCalendarEntryAggregate $aggregate, ?string $shiftSwapRequestId): void
    {
        $aggregate->assign(
            userId: 'user-1',
            workDate: '2026-08-16',
            workStyleId: 'style-1',
            shiftPatternId: null,
            dayType: 'weekday',
            isWorkingDay: true,
            isLegalHoliday: false,
            isCompanyHoliday: false,
            plannedStartAt: null,
            plannedEndAt: null,
            plannedBreakMinutes: 0,
            plannedBreakStartAt: null,
            plannedBreakEndAt: null,
            isPublished: true,
            isManuallyOverridden: true,
            assignedByUserId: 'user-1',
            shiftSwapRequestId: $shiftSwapRequestId,
        );
    }

    public function test_the_same_shift_swap_request_id_is_applied_only_once(): void
    {
        $aggregate = new EmployeeCalendarEntryAggregate;

        $this->assertFalse($aggregate->hasAppliedShiftSwap('req-1'));
        $this->assign($aggregate, 'req-1');
        $this->assertTrue($aggregate->hasAppliedShiftSwap('req-1'));
        $this->assign($aggregate, 'req-1');

        $this->assertCount(1, $aggregate->getRecordedEvents());
        $this->assertSame('req-1', $aggregate->getRecordedEvents()[0]->shiftSwapRequestId);
    }

    public function test_a_different_request_id_and_assignments_without_one_are_recorded(): void
    {
        $aggregate = new EmployeeCalendarEntryAggregate;

        $this->assign($aggregate, 'req-1');
        $this->assign($aggregate, 'req-2');
        $this->assign($aggregate, null);
        $this->assign($aggregate, null);

        $this->assertCount(4, $aggregate->getRecordedEvents());
        $this->assertTrue($aggregate->hasAppliedShiftSwap('req-2'));
    }
}
