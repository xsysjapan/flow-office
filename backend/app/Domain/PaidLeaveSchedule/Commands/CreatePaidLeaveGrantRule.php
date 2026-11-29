<?php

namespace App\Domain\PaidLeaveSchedule\Commands;

use App\Domain\EventSourcing\Contracts\Command;

/**
 * 有給の付与ルールを作成する。省略された項目(null)の既定値(80・6・12・年度はじめ一斉付与・有効)はHandlerが決める。
 * `steps`は付与日数の表の全件(区分・継続勤務月数・付与日数)。
 */
class CreatePaidLeaveGrantRule implements Command
{
    /**
     * @param  list<array<string, mixed>>  $steps
     */
    public function __construct(
        public readonly string $name,
        public readonly ?string $workStyleId,
        public readonly ?int $minAttendanceRate,
        public readonly ?int $firstGrantAfterMonths,
        public readonly ?int $grantCycleMonths,
        public readonly ?string $grantCycleType,
        public readonly ?bool $isActive,
        public readonly array $steps,
    ) {}
}
