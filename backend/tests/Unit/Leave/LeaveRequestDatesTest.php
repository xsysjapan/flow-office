<?php

namespace Tests\Unit\Leave;

use App\Domain\CompensatoryLeave\Events\CompensatoryLeaveRequested;
use App\Domain\EventSourcing\Exceptions\DomainRuleException;
use App\Domain\Leave\Support\LeaveRequestDates;
use App\Domain\PaidLeaveRequest\Events\PaidLeaveRequestLifecycleRequested;
use App\Domain\SpecialLeave\Events\SpecialLeaveRequested;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * 休暇申請の日の一覧の規則(正規化・拒否)と、申請のイベントの`days()`(旧イベントは[targetDate])の検証。DB非依存。
 */
class LeaveRequestDatesTest extends TestCase
{
    public function test_dates_are_sorted_ascending(): void
    {
        $this->assertSame(['2026-08-10', '2026-08-12', '2026-08-14'], LeaveRequestDates::normalize(['2026-08-14', '2026-08-10', '2026-08-12'], 'full'));
    }

    public function test_one_day_may_be_a_half_day_or_hourly(): void
    {
        $this->assertSame(['2026-08-10'], LeaveRequestDates::normalize(['2026-08-10'], 'am_half'));
        $this->assertSame(['2026-08-10'], LeaveRequestDates::normalize(['2026-08-10'], 'hourly'));
    }

    public function test_empty_is_rejected(): void
    {
        $this->expectException(DomainRuleException::class);
        LeaveRequestDates::normalize([], 'full');
    }

    /** @return list<string> 2026-08-01 から連続する n 日(重複・形式の検査を通る日の一覧) */
    private static function consecutiveDays(int $count): array
    {
        return array_map(
            static fn (int $i): string => date('Y-m-d', strtotime('2026-08-01 +'.$i.' days')),
            range(0, $count - 1),
        );
    }

    public function test_forty_days_is_the_maximum_and_is_accepted(): void
    {
        $days = self::consecutiveDays(LeaveRequestDates::MAX_DATES);

        $this->assertCount(40, $days);
        $this->assertSame($days, LeaveRequestDates::normalize($days, 'full'));
    }

    public function test_forty_one_days_is_rejected_with_the_limit_message(): void
    {
        $this->expectException(DomainRuleException::class);
        $this->expectExceptionMessage('一度に申請できるのは40日までです。');
        LeaveRequestDates::normalize(self::consecutiveDays(LeaveRequestDates::MAX_DATES + 1), 'full');
    }

    public function test_a_duplicate_day_is_rejected(): void
    {
        $this->expectException(DomainRuleException::class);
        $this->expectExceptionMessage('重複');
        LeaveRequestDates::normalize(['2026-08-10', '2026-08-10'], 'full');
    }

    public function test_a_non_ymd_day_is_rejected(): void
    {
        $this->expectException(DomainRuleException::class);
        LeaveRequestDates::normalize(['2026/08/10'], 'full');
    }

    /** @return array<string, array{0: string}> */
    public static function nonFullUnits(): array
    {
        return ['am_half' => ['am_half'], 'pm_half' => ['pm_half'], 'hourly' => ['hourly']];
    }

    #[DataProvider('nonFullUnits')]
    public function test_several_days_must_be_full_days(string $unit): void
    {
        $this->expectException(DomainRuleException::class);
        LeaveRequestDates::normalize(['2026-08-10', '2026-08-11'], $unit);
    }

    public function test_from_input_prefers_dates_and_falls_back_to_target_date(): void
    {
        $this->assertSame(['2026-08-10', '2026-08-11'], LeaveRequestDates::fromInput(['dates' => ['2026-08-10', '2026-08-11'], 'target_date' => '2026-08-12']));
        $this->assertSame(['2026-08-12'], LeaveRequestDates::fromInput(['target_date' => '2026-08-12']));
        $this->assertSame(['2026-08-12'], LeaveRequestDates::fromInput(['dates' => [], 'target_date' => '2026-08-12']));
        $this->assertSame([], LeaveRequestDates::fromInput([]));
    }

    public function test_label_shows_the_period_and_the_number_of_days(): void
    {
        $this->assertSame('2026-08-10', LeaveRequestDates::label(['2026-08-10']));
        $this->assertSame('2026-08-10〜2026-08-14(3日)', LeaveRequestDates::label(['2026-08-14', '2026-08-10', '2026-08-12']));
    }

    public function test_events_return_dates_and_an_old_event_returns_its_target_date(): void
    {
        $new = new PaidLeaveRequestLifecycleRequested('u', 'full', null, 2.0, 'a', null, targetDate: '2026-08-10', dates: ['2026-08-10', '2026-08-11']);
        $old = new PaidLeaveRequestLifecycleRequested('u', 'full', null, 1.0, 'a', null, targetDate: '2026-08-10');
        $special = new SpecialLeaveRequested('u', 1, 'full', null, 1.0, 'a', null, targetDate: '2026-08-10');
        $comp = new CompensatoryLeaveRequested('u', 'full', null, 1.0, null, 'a', null, targetDate: '2026-08-10');

        $this->assertSame(['2026-08-10', '2026-08-11'], $new->days());
        $this->assertSame(['2026-08-10'], $old->days());
        $this->assertSame(['2026-08-10'], $special->days());
        $this->assertSame(['2026-08-10'], $comp->days());
    }
}
