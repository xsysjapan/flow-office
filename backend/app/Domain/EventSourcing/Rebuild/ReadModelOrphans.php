<?php

namespace App\Domain\EventSourcing\Rebuild;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ReadModel表の孤児行(外部キーの参照先の行が無い子の行)の検出
 * (docs/changesets/20261204-release-migration-rehearsal-fixes 論点1)。
 *
 * 孤児は、表の外部キーの定義(単一列・複数列。参照先の表が存在するもの)から判断する。外部キーの列がすべて非NULLで、
 * 参照先に一致する行が無い行を孤児とする(NULLの外部キーは孤児にしない)。参照先の主キーの型(自動採番かUUIDか)は問わない。
 * 作り直しはイベントから再生するため、イベントから導出できない孤児は作り直しで消える。読み取りのみ。
 */
final class ReadModelOrphans
{
    public function __construct(private readonly ?string $connection = null) {}

    /**
     * 孤児行の数。孤児の無い表は含めない。
     *
     * @param  list<string>  $tables
     * @return array<string, int> 表 => 孤児行の数
     */
    public function counts(array $tables): array
    {
        $counts = [];
        foreach ($tables as $table) {
            $count = $this->count($table);
            if ($count > 0) {
                $counts[$table] = $count;
            }
        }

        return $counts;
    }

    /** 表の孤児行の数(どれかの外部キーで孤児になる行の数。外部キーが無ければ0)。 */
    public function count(string $table): int
    {
        $foreignKeys = $this->foreignKeys($table);
        if ($foreignKeys === []) {
            return 0;
        }

        return (int) $this->query($table)
            ->where(fn (Builder $query) => $this->anyOrphan($query, $table, $foreignKeys))
            ->count();
    }

    /** 孤児行を除く条件を付けたクエリ(外部キーが無ければそのまま)。 */
    public function excludeOrphans(Builder $query, string $table): Builder
    {
        $foreignKeys = $this->foreignKeys($table);
        if ($foreignKeys === []) {
            return $query;
        }

        return $query->whereNot(fn (Builder $inner) => $this->anyOrphan($inner, $table, $foreignKeys));
    }

    /**
     * 表の外部キーのうち、参照先の表が存在するもの。
     *
     * @return list<array{columns: list<string>, foreign_table: string, foreign_columns: list<string>}>
     */
    private function foreignKeys(string $table): array
    {
        $schema = Schema::connection($this->connection);
        if (! $schema->hasTable($table)) {
            return [];
        }

        $foreignKeys = [];
        foreach ($schema->getForeignKeys($table) as $foreignKey) {
            if (count($foreignKey['columns']) !== count($foreignKey['foreign_columns'])
                || ! $schema->hasTable($foreignKey['foreign_table'])) {
                continue;
            }
            $foreignKeys[] = [
                'columns' => array_values($foreignKey['columns']),
                'foreign_table' => $foreignKey['foreign_table'],
                'foreign_columns' => array_values($foreignKey['foreign_columns']),
            ];
        }

        return $foreignKeys;
    }

    /** @param  list<array{columns: list<string>, foreign_table: string, foreign_columns: list<string>}>  $foreignKeys */
    private function anyOrphan(Builder $query, string $table, array $foreignKeys): void
    {
        foreach ($foreignKeys as $index => $foreignKey) {
            $method = $index === 0 ? 'where' : 'orWhere';
            $query->{$method}(fn (Builder $inner) => $this->isOrphanBy($inner, $table, $foreignKey));
        }
    }

    /** @param  array{columns: list<string>, foreign_table: string, foreign_columns: list<string>}  $foreignKey */
    private function isOrphanBy(Builder $query, string $table, array $foreignKey): void
    {
        foreach ($foreignKey['columns'] as $column) {
            $query->whereNotNull("{$table}.{$column}");
        }
        $query->whereNotExists(function (Builder $parent) use ($table, $foreignKey): void {
            $parent->selectRaw('1')->from($foreignKey['foreign_table'].' as orphan_parent');
            foreach ($foreignKey['columns'] as $i => $column) {
                $parent->whereColumn("orphan_parent.{$foreignKey['foreign_columns'][$i]}", "{$table}.{$column}");
            }
        });
    }

    private function query(string $table): Builder
    {
        return DB::connection($this->connection)->table($table);
    }
}
