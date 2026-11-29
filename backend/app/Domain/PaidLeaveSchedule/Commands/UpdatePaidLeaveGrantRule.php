<?php

namespace App\Domain\PaidLeaveSchedule\Commands;

use App\Domain\EventSourcing\Contracts\Command;

/**
 * 有給の付与ルールを編集する。`workStyleIdGiven`が false のときは勤務形態を変えない(従来の部分更新と同じ)。
 * null の項目は現在の値を保つ。`steps`は全置換(空の配列なら段は全て消える)。
 *
 * @see CreatePaidLeaveGrantRule
 */
class UpdatePaidLeaveGrantRule implements Command
{
    /**
     * @param  list<array<string, mixed>>  $steps
     */
    public function __construct(
        public readonly string $ruleId,
        public readonly string $name,
        public readonly bool $workStyleIdGiven,
        public readonly ?string $workStyleId,
        public readonly ?int $minAttendanceRate,
        public readonly ?int $firstGrantAfterMonths,
        public readonly ?int $grantCycleMonths,
        public readonly ?string $grantCycleType,
        public readonly ?bool $isActive,
        public readonly array $steps,
    ) {}
}
