<?php

namespace App\Mcp\Support;

/**
 * 打刻の種別(backend の punch_type。POST/PUT /attendance-punches の値と一致させる)。mcp/はbackendのクラスを読まない。
 */
final class PunchType
{
    public const CLOCK_IN = 'clock_in';

    public const BREAK_START = 'break_start';

    public const BREAK_END = 'break_end';

    public const CLOCK_OUT = 'clock_out';

    /** @return string[] */
    public static function values(): array
    {
        return [self::CLOCK_IN, self::BREAK_START, self::BREAK_END, self::CLOCK_OUT];
    }
}
