<?php

namespace App\Domain\Attendance\Queries\Dto;

/**
 * 今日の勤怠の要約(overview の today ブロック用)。Eloquentモデルを含まない。
 */
final readonly class TodaySummary
{
    /**
     * @param  list<array{id: string, break_start_at: ?string, break_end_at: ?string}>  $breaks
     * @param  list<array{id: string, start_at: ?string, end_at: ?string, note: ?string}>  $leaveSegments
     * @param  list<array<string, mixed>>  $leaves
     */
    public function __construct(
        public string $workDate,
        public string $status,
        public ?string $plannedStartAt,
        public ?string $plannedEndAt,
        public array $breaks,
        public array $leaveSegments,
        public array $leaves,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'work_date' => $this->workDate,
            'status' => $this->status,
            'planned_start_at' => $this->plannedStartAt,
            'planned_end_at' => $this->plannedEndAt,
            'breaks' => $this->breaks,
            'leave_segments' => $this->leaveSegments,
            'leaves' => $this->leaves,
        ];
    }
}
