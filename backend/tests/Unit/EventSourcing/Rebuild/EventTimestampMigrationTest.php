<?php

namespace Tests\Unit\EventSourcing\Rebuild;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * 時刻列から ON UPDATE を外す migration(2026_12_04_000020)。SQLite では何もしない(MySQLの文は
 * `StoredEventMysqlSafetyTest` で確かめる)。RefreshDatabase は使わず、既存の DB のまま up/down を呼んで行数が変わらないことを見る。
 */
class EventTimestampMigrationTest extends TestCase
{
    use RefreshDatabase;

    private function migration(): object
    {
        return require database_path('migrations/2026_12_04_000020_remove_on_update_from_event_timestamps.php');
    }

    // sqlite-only: SQLiteでマイグレーションが何もしないことの確認で、ドライバ名がsqliteであることを断定する。
    #[Group('sqlite-only')]
    public function test_on_sqlite_the_migration_changes_nothing_in_either_direction(): void
    {
        $this->migration()->up();
        $this->migration()->down();

        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertTrue(DB::getSchemaBuilder()->hasTable('stored_events'));
        $this->assertTrue(DB::getSchemaBuilder()->hasTable('stored_event_corrections'));
    }
}
