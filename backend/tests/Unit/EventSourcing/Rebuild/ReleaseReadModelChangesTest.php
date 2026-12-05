<?php

namespace Tests\Unit\EventSourcing\Rebuild;

use App\Domain\EventSourcing\Rebuild\ReleaseReadModelChanges;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * リリース移行の作り直しで変わってよい表(`ReleaseReadModelChanges`)の規則と、新設の表の一覧(migration との突き合わせ)。
 */
class ReleaseReadModelChangesTest extends TestCase
{
    /** @return array{table: string, before: int, after: int, changed: bool} */
    private function row(string $table, int $before, int $after, bool $changed = false): array
    {
        return ['table' => $table, 'before' => $before, 'after' => $after, 'changed' => $changed || $before !== $after];
    }

    #[Test]
    public function the_new_derived_tables_are_exactly_the_tables_created_by_the_release_migrations(): void
    {
        $dir = dirname(__DIR__, 4).'/database/migrations';
        $created = [];
        foreach (glob($dir.'/*.php') as $file) {
            $name = basename($file);
            if (strcmp(substr($name, 0, 10), ReleaseReadModelChanges::CREATED_SINCE) < 0) {
                continue;
            }
            $source = file_get_contents($file);
            if (preg_match_all("/Schema::create\\('([a-z_]+)'/", $source, $matches)) {
                $created = [...$created, ...$matches[1]];
            }
            // 休暇の申請の日の子テーブルは、名前の一覧(private const TABLES)で作る。
            if (preg_match('/private const TABLES = \[(.*?)\];/s', $source, $block)) {
                preg_match_all("/'([a-z_]+)' => '/", $block[1], $names);
                $created = [...$created, ...$names[1]];
            }
        }
        // 端末の疎通確認の表は、作り直しの対象外の直接書き込みの表(論点2。派生テーブルではない)なので除く。
        $created = array_values(array_diff(array_unique($created), ['device_heartbeats']));
        sort($created);

        $expected = ReleaseReadModelChanges::emptyBeforeTables();
        sort($expected);

        $this->assertNotEmpty($created);
        $this->assertSame($created, $expected, 'リリースで新設した表(migration の create)と empty_before の一覧が一致すること');
    }

    #[Test]
    public function every_kind_has_its_table_listed_once(): void
    {
        $kinds = ReleaseReadModelChanges::kinds();
        $this->assertSame(array_values(array_unique(array_keys($kinds))), array_keys($kinds));
        $this->assertContains(ReleaseReadModelChanges::ID_ONLY, array_values($kinds));
        $this->assertContains(ReleaseReadModelChanges::DECLARED, array_values($kinds));
    }

    #[Test]
    public function a_new_table_that_changes_from_empty_is_allowed_but_not_one_that_had_rows(): void
    {
        $table = ReleaseReadModelChanges::emptyBeforeTables()[0];

        $this->assertSame([], ReleaseReadModelChanges::violations([$this->row($table, 0, 3)], [], []));
        $this->assertCount(1, ReleaseReadModelChanges::violations([$this->row($table, 2, 3)], [], []));
    }

    #[Test]
    public function a_table_outside_the_allowed_union_that_changes_is_a_violation(): void
    {
        $this->assertCount(1, ReleaseReadModelChanges::violations([$this->row('devices', 1, 2)], ['users'], []));
        $this->assertSame([], ReleaseReadModelChanges::violations([$this->row('devices', 1, 2)], ['devices'], []));
        $this->assertSame([], ReleaseReadModelChanges::violations([$this->row('devices', 1, 1)], [], []), '変わらない表は違反にしない');
        $this->assertCount(1, ReleaseReadModelChanges::violations([$this->row('devices', 1, 1, true)], [], []), '件数が同じでも内容が変われば違反');
    }

    #[Test]
    public function the_calendar_sources_pass_only_when_the_content_without_ids_is_equal(): void
    {
        $rows = [$this->row(ReleaseReadModelChanges::CALENDAR_SOURCES, 4, 4, true)];

        $this->assertSame([], ReleaseReadModelChanges::violations($rows, [], [ReleaseReadModelChanges::CALENDAR_SOURCES => true]));
        $this->assertCount(1, ReleaseReadModelChanges::violations($rows, [], [ReleaseReadModelChanges::CALENDAR_SOURCES => false]));
        $this->assertCount(1, ReleaseReadModelChanges::violations($rows, [], []), '比べていない場合は違反');
    }

    #[Test]
    public function the_declared_views_must_keep_their_row_count_but_may_change(): void
    {
        $view = 'attendance_day_leaves';

        $this->assertSame([], ReleaseReadModelChanges::violations([$this->row($view, 5, 5)], [], []));
        $this->assertCount(1, ReleaseReadModelChanges::violations([$this->row($view, 5, 6)], [], []));
    }

    #[Test]
    public function orphan_rows_are_excluded_and_the_row_count_must_drop_by_the_orphan_count(): void
    {
        $rows = [$this->row('attendance_breaks', 5, 3)];
        $orphans = ['attendance_breaks' => 2];

        $ok = ReleaseReadModelChanges::excludeOrphans($rows, $orphans, ['attendance_breaks' => 'h'], ['attendance_breaks' => 'h'], []);
        $this->assertSame([], $ok['violations']);
        $this->assertSame([['table' => 'attendance_breaks', 'before' => 3, 'after' => 3, 'changed' => false]], $ok['rows']);
        $this->assertSame([], ReleaseReadModelChanges::violations($ok['rows'], [], []));

        $wrongCount = ReleaseReadModelChanges::excludeOrphans([$this->row('attendance_breaks', 5, 4)], $orphans, ['attendance_breaks' => 'h'], ['attendance_breaks' => 'h'], []);
        $this->assertCount(1, $wrongCount['violations'], '減少が孤児の数と一致しない');
    }

    #[Test]
    public function a_change_other_than_the_orphans_fails_even_with_orphans(): void
    {
        $rows = [$this->row('attendance_daily_calculations', 5, 3)];
        $result = ReleaseReadModelChanges::excludeOrphans($rows, ['attendance_daily_calculations' => 2], ['attendance_daily_calculations' => 'a'], ['attendance_daily_calculations' => 'b'], []);

        $this->assertSame([], $result['violations']);
        $this->assertCount(1, ReleaseReadModelChanges::violations($result['rows'], [], []), '孤児以外が変わった');
    }

    #[Test]
    public function allowed_tables_and_tables_without_orphans_are_passed_through(): void
    {
        $rows = [$this->row('calendar_bulk_operation_targets', 5, 5, true), $this->row('users', 2, 2)];
        $result = ReleaseReadModelChanges::excludeOrphans($rows, ['calendar_bulk_operation_targets' => 1], [], [], ['calendar_bulk_operation_targets']);

        $this->assertSame($rows, $result['rows']);
        $this->assertSame([], $result['violations']);
    }
}
