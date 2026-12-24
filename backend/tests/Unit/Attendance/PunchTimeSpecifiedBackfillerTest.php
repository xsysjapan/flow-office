<?php

namespace Tests\Unit\Attendance;

use App\Domain\Attendance\Migration\PunchTimeSpecifiedBackfiller;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * 過去の打刻の時刻指定の判定(source=web の punchedAt の秒以下が全て0か)の業務ルール単体テスト
 * (変更セット 20261224-punch-time-specified 決定3)。DBは使わない。
 */
class PunchTimeSpecifiedBackfillerTest extends TestCase
{
    /** @return iterable<string, array{string, bool|null}> */
    public static function punchedAtCases(): iterable
    {
        yield '秒0ちょうど(オフセット付き)は true' => ['2026-07-09T09:00:00+09:00', true];
        yield '秒0ちょうど(UTC)は true' => ['2026-07-09T00:00:00Z', true];
        yield '1秒は false' => ['2026-07-09T09:00:01+09:00', false];
        yield 'ミリ秒が0以外なら false' => ['2026-07-09T09:00:00.250+09:00', false];
        yield 'ミリ秒が全て0なら true' => ['2026-07-09T09:00:00.000+09:00', true];
        yield 'マイクロ秒が0以外なら false' => ['2026-07-09T09:00:00.000001+09:00', false];
        yield '小数部が無く秒も無い値は00秒とみなす' => ['2026-07-09T09:00+09:00', true];
        yield '時刻の区切りが無い値は判定できない(null)' => ['2026-07-09 09:00:00', null];
    }

    #[DataProvider('punchedAtCases')]
    public function test_the_seconds_and_fractions_decide_whether_a_web_punch_was_time_specified(string $punchedAt, ?bool $expected): void
    {
        $this->assertSame($expected, PunchTimeSpecifiedBackfiller::isZeroSecond($punchedAt));
    }
}
