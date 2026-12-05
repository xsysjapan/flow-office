<?php

namespace Tests\Unit\EventSourcing\Rebuild;

use App\Domain\EventSourcing\Rebuild\GrantRuleBackfillPlanner;
use PHPUnit\Framework\TestCase;

/**
 * 旧い行の間に、新しいイベントを発生時刻の順に入れる位置の計算(`GrantRuleBackfillPlanner::place`)の単体テスト
 * (docs/changesets/20261128-grant-rules-events 論点3b。data-correction の「id・版の振り直し」)。
 */
class GrantRuleBackfillPlacementTest extends TestCase
{
    /** @return list<array{id: int, created_at: string}> */
    private function old(string ...$times): array
    {
        return array_map(fn (string $time, int $i) => ['id' => $i + 1, 'created_at' => $time], $times, array_keys($times));
    }

    public function test_a_new_event_is_placed_before_the_old_events_that_are_later_in_time(): void
    {
        // 旧: 1(10:00) 2(12:00) 3(14:00)。新: 11:00 のイベントは 2 の前、13:00 のイベントは 3 の前に入る。
        $placed = GrantRuleBackfillPlanner::place($this->old('2026-01-01 10:00:00', '2026-01-01 12:00:00', '2026-01-01 14:00:00'), ['2026-01-01 11:00:00', '2026-01-01 13:00:00']);

        $this->assertSame([1 => 1, 2 => 3, 3 => 5], $placed['targets']);
        $this->assertSame([2, 4], $placed['new']);
        $this->assertSame(5, $placed['total']);
    }

    public function test_events_older_than_everything_go_first_and_newer_ones_go_last(): void
    {
        $placed = GrantRuleBackfillPlanner::place($this->old('2026-02-01 00:00:00', '2026-02-02 00:00:00'), ['2026-01-01 00:00:00', '2026-03-01 00:00:00']);

        $this->assertSame([1 => 2, 2 => 3], $placed['targets']);
        $this->assertSame([1, 4], $placed['new']);
        $this->assertSame(4, $placed['total']);
    }

    public function test_an_event_at_the_same_time_as_an_old_event_goes_after_it(): void
    {
        $placed = GrantRuleBackfillPlanner::place($this->old('2026-01-01 10:00:00', '2026-01-01 12:00:00'), ['2026-01-01 12:00:00']);

        $this->assertSame([1 => 1, 2 => 2], $placed['targets']);
        $this->assertSame([3], $placed['new']);
    }

    public function test_new_events_keep_their_order_and_gaps_in_the_old_ids_do_not_matter(): void
    {
        // 旧のidは飛んでいてもよい(1, 7)。新しいイベントは発生順のまま、旧の行の前後に連番で入る。
        // 新 A(01-01)・B(01-01)は旧1(01-05)の前、C(01-07)は旧7(01-09)の前。
        $old = [['id' => 1, 'created_at' => '2026-01-05 00:00:00'], ['id' => 7, 'created_at' => '2026-01-09 00:00:00']];
        $placed = GrantRuleBackfillPlanner::place($old, ['2026-01-01 00:00:00', '2026-01-01 00:00:00', '2026-01-07 00:00:00']);

        $this->assertSame([1, 2, 4], $placed['new']);
        $this->assertSame([1 => 3, 7 => 5], $placed['targets']);
        $this->assertSame(5, $placed['total']);
    }

    public function test_with_no_old_events_the_new_ones_are_numbered_from_one(): void
    {
        $placed = GrantRuleBackfillPlanner::place([], ['2026-01-01 00:00:00', '2026-01-02 00:00:00']);

        $this->assertSame([1, 2], $placed['new']);
        $this->assertSame([], $placed['targets']);
        $this->assertSame(2, $placed['total']);
    }
}
