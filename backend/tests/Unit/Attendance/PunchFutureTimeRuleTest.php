<?php

namespace Tests\Unit\Attendance;

use App\Domain\Attendance\Support\PunchFutureTimeRule;
use App\Domain\EventSourcing\Exceptions\DomainRuleException;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\TestCase;

/**
 * 利用者が指定した打刻時刻の未来時刻の判定(業務ルールの単体テスト。変更セット 20261224-punch-time-specified 決定7)。
 * 基準時刻は引数で渡し、境界(+5分ちょうどは可、+5分1秒は不可)とオフセット違いを確かめる。
 */
class PunchFutureTimeRuleTest extends TestCase
{
    private function now(): Carbon
    {
        return Carbon::parse('2026-07-09T12:00:00+09:00');
    }

    public function test_a_time_in_the_past_is_accepted(): void
    {
        PunchFutureTimeRule::assertNotFuture('2026-07-09T11:59:59+09:00', $this->now());
        $this->addToAssertionCount(1);
    }

    public function test_exactly_five_minutes_ahead_is_accepted(): void
    {
        PunchFutureTimeRule::assertNotFuture('2026-07-09T12:05:00+09:00', $this->now());
        $this->addToAssertionCount(1);
    }

    public function test_one_second_beyond_five_minutes_is_rejected_with_the_message(): void
    {
        try {
            PunchFutureTimeRule::assertNotFuture('2026-07-09T12:05:01+09:00', $this->now());
            $this->fail('未来時刻が拒否されませんでした。');
        } catch (DomainRuleException $e) {
            $this->assertSame('未来の時刻は指定できません。', $e->getMessage());
        }
    }

    public function test_offsets_are_compared_as_absolute_instants(): void
    {
        // 12:05+09:00 = 03:05Z(許容の上限)。同じ瞬間をUTCで書いても可、1秒でも超えれば不可。
        PunchFutureTimeRule::assertNotFuture('2026-07-09T03:05:00Z', $this->now());

        $this->expectException(DomainRuleException::class);
        PunchFutureTimeRule::assertNotFuture('2026-07-09T03:05:01Z', $this->now());
    }

    public function test_a_wall_clock_number_that_looks_earlier_can_still_be_future(): void
    {
        // 08:30+05:00 = 03:30Z = 12:30+09:00 で未来(壁時計の数字だけ見ると 12:00 より前に見える)。
        $this->expectException(DomainRuleException::class);
        PunchFutureTimeRule::assertNotFuture('2026-07-09T08:30:00+05:00', $this->now());
    }

    public function test_a_wall_clock_number_that_looks_later_can_still_be_past(): void
    {
        // 2026-07-08T22:00-05:00 = 2026-07-09T03:00Z = 12:00+09:00(基準と同じ瞬間)。壁時計の数字は前日に見えるが、許容される。
        PunchFutureTimeRule::assertNotFuture('2026-07-08T22:00:00-05:00', $this->now());
        $this->addToAssertionCount(1);
    }
}
