<?php

namespace Tests\Unit\EventSourcing\Rebuild;

use App\Domain\EventSourcing\Rebuild\ReadModelRowDiff;
use Tests\TestCase;

/**
 * 作り直しの前後の行の違い(ReadModelRowDiff)。追加・削除・内容の違い・除外列・上限20件・値を出さないことを確かめる。
 * 指紋は正規化済みの行から作るので、DBは使わない。
 */
class ReadModelRowDiffTest extends TestCase
{
    /** @return list<array<string, string>> */
    private function rows(array $values): array
    {
        return array_map(fn (string $status) => ['name' => 'Alpha', 'status' => $status], $values);
    }

    public function test_the_same_rows_have_no_difference(): void
    {
        $before = ReadModelRowDiff::fromRows($this->rows(['active', 'revoked']), ['a', 'b']);
        $after = ReadModelRowDiff::fromRows($this->rows(['revoked', 'active']), ['b', 'a']);

        $diff = ReadModelRowDiff::diff('application_integrations', $before, $after);

        $this->assertSame([], $diff['added']);
        $this->assertSame([], $diff['removed']);
        $this->assertSame([], $diff['changed']);
    }

    public function test_added_removed_and_changed_rows_are_told_apart_with_the_changed_columns(): void
    {
        $before = ReadModelRowDiff::fromRows(
            [['name' => 'Alpha', 'status' => 'active', 'expires_at' => '2026-12-31 00:00:00'], ['name' => 'Beta', 'status' => 'active', 'expires_at' => null]],
            ['a', 'b'],
        );
        $after = ReadModelRowDiff::fromRows(
            [['name' => 'Alpha', 'status' => 'revoked', 'expires_at' => '2027-01-31 00:00:00'], ['name' => 'Gamma', 'status' => 'active', 'expires_at' => null]],
            ['a', 'c'],
        );

        $diff = ReadModelRowDiff::diff('application_integrations', $before, $after);

        $this->assertSame(['c'], $diff['added']);
        $this->assertSame(['b'], $diff['removed']);
        // 違った列は名前順。
        $this->assertSame([['id' => 'a', 'columns' => ['expires_at', 'status']]], $diff['changed']);
        $this->assertSame(2, $diff['before']);
        $this->assertSame(2, $diff['after']);
    }

    public function test_a_column_that_only_exists_on_one_side_counts_as_changed(): void
    {
        $before = ReadModelRowDiff::fromRows([['name' => 'Alpha']], ['a']);
        $after = ReadModelRowDiff::fromRows([['name' => 'Alpha', 'note' => 'x']], ['a']);

        $diff = ReadModelRowDiff::diff('t', $before, $after);

        $this->assertSame([['id' => 'a', 'columns' => ['note']]], $diff['changed']);
    }

    public function test_a_table_without_row_ids_only_reports_counts(): void
    {
        $before = ReadModelRowDiff::fromRows($this->rows(['active']), null);
        $after = ReadModelRowDiff::fromRows($this->rows(['revoked', 'active']), null);

        $diff = ReadModelRowDiff::diff('plain_table', $before, $after);

        $this->assertFalse($diff['keyed']);
        $this->assertSame([], $diff['changed']);
        $this->assertSame(
            'plain_table: 行IDが無いため、どの行が違うかは分かりません(作り直し前 1 件・後 2 件)',
            ReadModelRowDiff::describe($diff),
        );
    }

    public function test_the_description_names_the_table_rows_and_columns_but_never_the_values(): void
    {
        $before = ReadModelRowDiff::fromRows([['token' => 'SECRET-OLD', 'status' => 'active']], ['a']);
        $after = ReadModelRowDiff::fromRows([['token' => 'SECRET-NEW', 'status' => 'active']], ['a']);

        $line = ReadModelRowDiff::describe(ReadModelRowDiff::diff('application_integrations', $before, $after));

        $this->assertSame('application_integrations: 内容が違う行 1件(id: a)、違った列: token', $line);
        $this->assertStringNotContainsString('SECRET', $line);
    }

    public function test_the_row_ids_are_limited_to_twenty_per_kind(): void
    {
        $values = array_map(fn (int $i) => 'v'.$i, range(1, 25));
        $ids = array_map(fn (int $i) => (string) $i, range(1, 25));
        $before = ReadModelRowDiff::fromRows([], []);
        $after = ReadModelRowDiff::fromRows(array_map(fn (string $v) => ['value' => $v], $values), $ids);

        $diff = ReadModelRowDiff::diff('t', $before, $after);
        $line = ReadModelRowDiff::describe($diff);

        $this->assertCount(25, $diff['added']);
        $this->assertSame('t: 追加された行 25件(id: '.implode(', ', range(1, 20)).'、ほか5件)', $line);
    }

    public function test_the_changed_rows_are_limited_to_twenty_ids_and_count_the_rest(): void
    {
        $ids = array_map(fn (int $i) => (string) $i, range(1, 22));
        $before = ReadModelRowDiff::fromRows(array_map(fn () => ['value' => 'old'], $ids), $ids);
        $after = ReadModelRowDiff::fromRows(array_map(fn () => ['value' => 'new'], $ids), $ids);

        $line = ReadModelRowDiff::describe(ReadModelRowDiff::diff('t', $before, $after));

        $this->assertSame('t: 内容が違う行 22件(id: '.implode(', ', range(1, 20)).'、ほか2件)、違った列: value', $line);
    }
}
