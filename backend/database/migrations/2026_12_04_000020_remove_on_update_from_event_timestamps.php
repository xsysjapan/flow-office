<?php

use App\Domain\EventSourcing\Rebuild\StoredEventTimestampColumns;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * `stored_events.created_at`・`stored_event_corrections.applied_at` から ON UPDATE CURRENT_TIMESTAMP を外す(MySQLのみ)。
 * 本番の MySQL 5.7 では、これらの列が `DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP` で作られており、
 * 列を指定しない UPDATE(番号の振り直し・補正)で実行時刻に上書きされる。列の型・NULL可否・既定値は変えない
 * (既存の値も変わらない)。SQLite には ON UPDATE が無いので何もしない。リリース移行より前に実行する(移行の事前検査が確かめる)。
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->alter(withOnUpdate: false);
    }

    public function down(): void
    {
        $this->alter(withOnUpdate: true);
    }

    private function alter(bool $withOnUpdate): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            return;
        }
        foreach (['stored_events', 'stored_event_corrections'] as $table) {
            DB::statement(StoredEventTimestampColumns::alterStatement($table, $withOnUpdate));
        }
    }
};
