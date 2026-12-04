<?php

namespace Tests\Unit\EventSourcing\Rebuild;

use App\Domain\EventSourcing\Rebuild\StoredEventAutoIncrement;
use App\Domain\EventSourcing\Rebuild\StoredEventTimestampColumns;
use Illuminate\Database\Query\Expression;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * MySQL 5.7 本番向けの安全策の単体テスト(実機のMySQLが無いので、発行する文と判定を直接確かめる)。
 * - AUTO_INCREMENT の同期(番号の振り直しの後、MAX(id)+1 に合わせる。MySQLのみ)
 * - 時刻列の ON UPDATE 対策(UPDATE の SET に列の自己代入を入れる・ON UPDATE の検出・列定義を直す文)
 */
class StoredEventMysqlSafetyTest extends TestCase
{
    #[Test]
    public function the_auto_increment_is_set_to_the_maximum_id_plus_one_on_mysql(): void
    {
        $this->assertSame('ALTER TABLE `stored_events` AUTO_INCREMENT = 11', (new StoredEventAutoIncrement('mysql'))->statementFor(10));
        $this->assertSame('ALTER TABLE `stored_events` AUTO_INCREMENT = 1', (new StoredEventAutoIncrement('mysql'))->statementFor(0));
    }

    #[Test]
    public function the_auto_increment_is_not_touched_on_other_drivers(): void
    {
        $this->assertNull((new StoredEventAutoIncrement('sqlite'))->statementFor(10));
        $this->assertNull((new StoredEventAutoIncrement('sqlite'))->sync(), 'SQLite は DB に触れず何もしない');
    }

    #[Test]
    public function the_self_assignment_keeps_the_time_column_when_the_row_is_updated(): void
    {
        $events = StoredEventTimestampColumns::keepCurrent('stored_events');
        $corrections = StoredEventTimestampColumns::keepCurrent('stored_event_corrections');

        $this->assertSame(['created_at'], array_keys($events));
        $this->assertInstanceOf(Expression::class, $events['created_at']);
        $grammar = app('db')->connection()->getQueryGrammar();
        $this->assertSame('created_at', $events['created_at']->getValue($grammar));
        $this->assertSame(['applied_at'], array_keys($corrections));
        $this->assertSame('applied_at', $corrections['applied_at']->getValue($grammar));
    }

    #[Test]
    public function an_unknown_table_has_no_time_column_to_keep(): void
    {
        $this->expectException(InvalidArgumentException::class);
        StoredEventTimestampColumns::keepCurrent('users');
    }

    #[Test]
    public function every_update_of_the_event_tables_in_the_app_keeps_the_time_column(): void
    {
        $root = dirname(__DIR__, 4).'/app';
        $checked = 0;
        $missing = [];
        $pattern = "/DB::table\\((?:'stored_events'|'stored_event_corrections'|(?:StoredEventCorrector::|self::)?LOG_TABLE)\\)(?:(?!;).)*?->update\\(((?:(?!;).)*)/s";
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            preg_match_all($pattern, (string) file_get_contents($file->getPathname()), $matches);
            foreach ($matches[1] as $argument) {
                $checked++;
                // 自己代入(keepCurrent)か、時刻列へ値を明示的に代入する文(明示的な代入も自動更新を止める。
                // 例: AttendanceBackOfficeTaskHistoryBackfiller は created_at に発生時刻を代入する)。
                $explicit = (bool) preg_match("/'(created_at|applied_at)'\\s*=>/", $argument);
                if (! str_contains($argument, 'keepCurrent') && ! $explicit) {
                    $missing[] = $file->getPathname();
                }
            }
        }

        $this->assertGreaterThanOrEqual(8, $checked, 'UPDATE の文を見つけている(走査が効いている)');
        $this->assertSame([], $missing, 'stored_events・補正ログの UPDATE は時刻列を自己代入する');
    }

    #[Test]
    public function on_update_columns_are_found_from_the_information_schema_rows(): void
    {
        $rows = [
            ['table' => 'stored_events', 'column' => 'created_at', 'extra' => 'on update CURRENT_TIMESTAMP'],
            ['table' => 'stored_event_corrections', 'column' => 'applied_at', 'extra' => ''],
            ['table' => 'stored_event_corrections', 'column' => 'stored_event_id', 'extra' => 'on update CURRENT_TIMESTAMP'],
        ];

        $this->assertSame(['stored_events.created_at'], StoredEventTimestampColumns::onUpdateColumns($rows));
        $this->assertSame([], StoredEventTimestampColumns::onUpdateColumnsInDatabase('sqlite'));
    }

    #[Test]
    public function the_migration_statements_keep_the_type_and_default_and_only_add_or_remove_on_update(): void
    {
        $this->assertSame(
            'ALTER TABLE `stored_events` MODIFY `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP',
            StoredEventTimestampColumns::alterStatement('stored_events', false),
        );
        $this->assertSame(
            'ALTER TABLE `stored_event_corrections` MODIFY `applied_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
            StoredEventTimestampColumns::alterStatement('stored_event_corrections', true),
        );
    }
}
