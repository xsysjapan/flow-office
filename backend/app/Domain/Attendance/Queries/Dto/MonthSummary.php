<?php

namespace App\Domain\Attendance\Queries\Dto;

/**
 * 月次勤怠の要約(overview の month ブロック用)。Eloquentモデルを含まない。
 */
final readonly class MonthSummary
{
    public function __construct(
        public string $yearMonth,
        public string $status,
        public int $overtimeMinutes,
        public int $workedDays,
    ) {}

    /**
     * @return array{year_month: string, status: string, overtime_minutes: int, worked_days: int}
     */
    public function toArray(): array
    {
        return [
            'year_month' => $this->yearMonth,
            'status' => $this->status,
            'overtime_minutes' => $this->overtimeMinutes,
            'worked_days' => $this->workedDays,
        ];
    }
}
