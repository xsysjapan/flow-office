<?php

namespace App\Domain\EventSourcing\Rebuild;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * イベントの時刻列(`stored_events.created_at`・`stored_event_corrections.applied_at`)の ON UPDATE 対策
 * (docs/changesets/20261204-release-migration-rehearsal-fixes の追加指摘・MySQL 5.7 本番の確認済み)。
 *
 * 本番の MySQL 5.7(`explicit_defaults_for_timestamp=0`)では、これらの列は `timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP
 * ON UPDATE CURRENT_TIMESTAMP` である。列を指定しない UPDATE(振り直し・補正)で実行時刻に上書きされてしまうため、
 * 次の2つで防ぐ: (1) UPDATE の SET に列を自分自身で代入する(`keepCurrent`。明示的な代入は自動更新を止める)、
 * (2) 列から ON UPDATE を外す migration(MySQLのみ。`alterStatement`)。(過去のリリース移行は (2) が済んでいることを事前検査した。移行は完了済みで実装は削除済み)
 */
final class StoredEventTimestampColumns
{
    /** 表 => 時刻の列。 */
    public const COLUMNS = [
        'stored_events' => 'created_at',
        'stored_event_corrections' => 'applied_at',
    ];

    /**
     * UPDATE の SET に入れる自己代入(`列 = 列`)。`['created_at' => DB::raw('created_at')]` を返す。
     *
     * @return array<string, \Illuminate\Contracts\Database\Query\Expression>
     */
    public static function keepCurrent(string $table): array
    {
        $column = self::columnOf($table);

        return [$column => DB::raw($column)];
    }

    /**
     * ON UPDATE CURRENT_TIMESTAMP が付いている時刻列(表.列)。
     *
     * @param  list<array{table: string, column: string, extra: string}>  $rows  information_schema.COLUMNS の該当行
     * @return list<string>
     */
    public static function onUpdateColumns(array $rows): array
    {
        $found = [];
        foreach ($rows as $row) {
            if (($row['column'] === self::COLUMNS[$row['table']] ?? null) && stripos($row['extra'], 'on update') !== false) {
                $found[] = $row['table'].'.'.$row['column'];
            }
        }

        return $found;
    }

    /**
     * 本番(MySQL)の時刻列のうち ON UPDATE が残っているもの。MySQL以外は常に空。
     *
     * @return list<string>
     */
    public static function onUpdateColumnsInDatabase(string $driver): array
    {
        if ($driver !== 'mysql') {
            return [];
        }
        $rows = DB::select(
            'SELECT TABLE_NAME AS `table`, COLUMN_NAME AS `column`, EXTRA AS `extra` FROM information_schema.COLUMNS '
            .'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (?, ?)',
            array_keys(self::COLUMNS),
        );

        return self::onUpdateColumns(array_map(fn ($row) => (array) $row, $rows));
    }

    /**
     * MySQL の列の定義を直す文(NULL可否・既定値は現状維持。ON UPDATE は付けない場合は外れる)。
     */
    public static function alterStatement(string $table, bool $withOnUpdate): string
    {
        $column = self::columnOf($table);
        $statement = "ALTER TABLE `{$table}` MODIFY `{$column}` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP";

        return $withOnUpdate ? $statement.' ON UPDATE CURRENT_TIMESTAMP' : $statement;
    }

    private static function columnOf(string $table): string
    {
        return self::COLUMNS[$table] ?? throw new InvalidArgumentException("時刻の列を持たない表です: {$table}");
    }
}
