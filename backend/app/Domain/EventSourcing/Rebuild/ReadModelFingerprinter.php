<?php

namespace App\Domain\EventSourcing\Rebuild;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ReadModelの「件数」と「行の内容のハッシュ」(論点19 決定6。作り直し前のDBと、全ReadModelを空にして再生したDBの比較用)。
 *
 * 読み取りのみ。比較から除く列: created_at・updated_at、stored_events.id を指す列(EXCLUDED_COLUMNS)、
 * 自動採番の整数主キー(UUID等の主キーは比較に含める)。
 * 自動採番の整数主キーを参照する外部キー列は、作り直しで採番が変わるため、参照先の行の内容(参照先の主キーを除いた
 * 正規化値のハッシュ)に置き換えて比較する(外部キーの定義から自動で判断する。参照先が無い孤児は
 * ORPHAN_MARK にして差分として出す)。
 * 残った列を名前順に並べて各行を正規化した文字列にし、行の文字列をソートして連結し、sha256を取る。
 * DBの種類(MySQL/SQLite)に依らず同じ値になるよう、正規化はPHP側で行う。
 */
final class ReadModelFingerprinter
{
    /**
     * 比較から除く列。stored_events.id を指す列(マイグレーションの実際の列名。stored_event_id と、
     * paid_leave_fiscal_year_settings の last_changed_event_id)と、時刻列。
     *
     * @var list<string>
     */
    public const EXCLUDED_COLUMNS = ['created_at', 'updated_at', 'stored_event_id', 'last_changed_event_id'];

    /** 参照先の行が無い(孤児の)外部キー列の値。参照先の内容のハッシュ(`ref:...`)と区別できる。 */
    public const ORPHAN_MARK = 'ORPHAN';

    private const CHUNK = 1000;

    /**
     * 参照先の表ごとの「自動採番の主キー(文字列) => 行の内容のハッシュ」(同じインスタンスの中で使い回す)。
     *
     * @var array<string, array<string, string>>
     */
    private array $contentIndexes = [];

    /**
     * 表ごとのスキーマ調査の結果(同じインスタンスの中で使い回す。プロセス全体では共有しない)。
     *
     * @var array<string, list<array<string, mixed>>>
     */
    private array $columnsCache = [];

    /** @var array<string, list<array<string, mixed>>> */
    private array $foreignKeysCache = [];

    /** @var array<string, list<array<string, mixed>>> */
    private array $indexesCache = [];

    /** @param  string|null  $connection 読む接続名(null は既定の接続) */
    public function __construct(private readonly ?string $connection = null) {}

    /**
     * @return array{count: int, hash: string}|null テーブルが無ければ null
     */
    public function fingerprint(string $table): ?array
    {
        $lines = $this->rows($table);
        if ($lines === null) {
            return null;
        }

        return ['count' => count($lines), 'hash' => hash('sha256', implode("\n", $lines))];
    }

    /**
     * 正規化した行(ソート済み)。テーブルが無ければ null。
     *
     * @return list<string>|null
     */
    public function rows(string $table): ?array
    {
        $data = $this->normalizedRows($table);
        if ($data === null) {
            return null;
        }

        $lines = array_map(
            fn (array $normalized) => json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            $data['rows'],
        );
        sort($lines, SORT_STRING);

        return $lines;
    }

    /**
     * 比較対象の列だけを正規化した行(列名 => 文字列)。テーブルが無ければ null。
     * key は、行の同一性に使える主キー列(自動採番の整数主キー・複合主キー・主キー無しは null)。
     * kinds は比較対象の列名 => 型の種別(integer/decimal/date/datetime/json_or_text/string)。
     *
     * @return array{key: string|null, kinds: array<string, string>, rows: list<array<string, string>>}|null
     */
    public function normalizedRows(string $table): ?array
    {
        $data = $this->collect($table, [$table]);
        if ($data === null) {
            return null;
        }

        return ['key' => $data['key'], 'kinds' => $data['kinds'], 'rows' => $data['rows']];
    }

    /**
     * 正規化した行と、各行の行ID(1列の主キーの値、または自動採番の整数主キー。どちらも無ければ ids は null)。読み取りのみ。
     * 行の並びは rows と ids で同じ。診断(ReadModelRowDiff)で、作り直しの前後の行を行ID単位で比べるために使う。
     *
     * @return array{ids: list<string>|null, rows: list<array<string, string>>}|null テーブルが無ければ null
     */
    public function identifiedRows(string $table): ?array
    {
        $data = $this->collect($table, [$table]);
        if ($data === null) {
            return null;
        }
        if ($data['key'] !== null) {
            return ['ids' => array_map(fn (array $row) => (string) $row[$data['key']], $data['rows']), 'rows' => $data['rows']];
        }
        if ($this->autoIncrementPrimary($table) !== null) {
            return ['ids' => $data['ids'], 'rows' => $data['rows']];
        }

        return ['ids' => null, 'rows' => $data['rows']];
    }

    /**
     * 正規化した行と、各行の自動採番の主キー(ids。行と同じ順。自動採番の主キーが無ければ空)。
     *
     * @param  list<string>  $stack  参照をたどっている表(循環の検出用)
     * @return array{key: string|null, kinds: array<string, string>, rows: list<array<string, string>>, ids: list<string>}|null
     */
    private function collect(string $table, array $stack): ?array
    {
        $schema = Schema::connection($this->connection);
        if (! $schema->hasTable($table)) {
            return null;
        }

        $columns = $this->columns($table);
        $primary = $this->primaryKeyColumn($table);
        $autoIncrementPrimary = $this->autoIncrementPrimary($table);
        $references = $this->autoIncrementReferences($table, $stack);

        $types = [];
        foreach ($columns as $column) {
            $name = $column['name'];
            if (in_array($name, self::EXCLUDED_COLUMNS, true) || $name === $autoIncrementPrimary) {
                continue;
            }
            $types[$name] = isset($references[$name]) ? 'string' : $this->kind($column['type_name']);
        }
        ksort($types);

        $result = [];
        $ids = [];
        $handle = function ($rows) use ($types, $references, $autoIncrementPrimary, $stack, &$result, &$ids): void {
            foreach ($rows as $row) {
                $row = (array) $row;
                $normalized = [];
                foreach ($types as $name => $kind) {
                    $normalized[$name] = isset($references[$name])
                        ? $this->normalizeReference($row[$name] ?? null, $references[$name], $stack)
                        : $this->normalize($row[$name] ?? null, $kind);
                }
                $result[] = $normalized;
                if ($autoIncrementPrimary !== null) {
                    $ids[] = (string) (int) $row[$autoIncrementPrimary];
                }
            }
        };

        $db = DB::connection($this->connection);
        $base = $db->table($table);
        if ($primary !== null) {
            $base->chunkById(self::CHUNK, $handle, $primary);
        } else {
            $query = $base;
            foreach (array_column($columns, 'name') as $name) {
                $query->orderBy($name);
            }
            $query->chunk(self::CHUNK, $handle);
        }

        $key = ($primary !== null && $primary !== $autoIncrementPrimary && isset($types[$primary])) ? $primary : null;

        return ['key' => $key, 'kinds' => $types, 'rows' => $result, 'ids' => $ids];
    }

    /** @return list<array<string, mixed>> */
    private function columns(string $table): array
    {
        return $this->columnsCache[$table] ??= Schema::connection($this->connection)->getColumns($table);
    }

    /** @return list<array<string, mixed>> */
    private function foreignKeys(string $table): array
    {
        return $this->foreignKeysCache[$table] ??= Schema::connection($this->connection)->getForeignKeys($table);
    }

    /** @return list<array<string, mixed>> */
    private function indexes(string $table): array
    {
        return $this->indexesCache[$table] ??= Schema::connection($this->connection)->getIndexes($table);
    }

    /** 自動採番の整数主キーの列名(無ければ null)。 */
    private function autoIncrementPrimary(string $table): ?string
    {
        $primary = $this->primaryKeyColumn($table);
        if ($primary === null) {
            return null;
        }
        foreach ($this->columns($table) as $column) {
            if ($column['name'] === $primary && ($column['auto_increment'] ?? false)
                && $this->kind($column['type_name']) === 'integer') {
                return $primary;
            }
        }

        return null;
    }

    /**
     * 自動採番の整数主キーを参照する外部キー列(1列の外部キーだけ)。外部キーの定義から自動で判断する。
     * 循環(参照先をたどる途中で自分に戻る)する参照は、そのまま(生の値で)比較する。
     *
     * @param  list<string>  $stack
     * @return array<string, string> 列名 => 参照先の表
     */
    private function autoIncrementReferences(string $table, array $stack): array
    {
        $schema = Schema::connection($this->connection);
        $references = [];
        foreach ($this->foreignKeys($table) as $foreignKey) {
            if (count($foreignKey['columns']) !== 1 || count($foreignKey['foreign_columns']) !== 1) {
                continue;
            }
            $foreignTable = $foreignKey['foreign_table'];
            if (in_array($foreignTable, $stack, true) || ! $schema->hasTable($foreignTable)) {
                continue;
            }
            if ($this->autoIncrementPrimary($foreignTable) !== $foreignKey['foreign_columns'][0]) {
                continue;
            }
            $references[$foreignKey['columns'][0]] = $foreignTable;
        }

        return $references;
    }

    /**
     * 参照先の行の内容のハッシュ。参照先が無ければ ORPHAN_MARK、参照がnullなら 'NULL'。
     *
     * @param  list<string>  $stack
     */
    private function normalizeReference(mixed $value, string $foreignTable, array $stack): string
    {
        if ($value === null) {
            return 'NULL';
        }
        $index = $this->contentIndexes[$foreignTable] ??= $this->buildContentIndex($foreignTable, $stack);

        return $index[(string) (int) $value] ?? self::ORPHAN_MARK;
    }

    /**
     * @param  list<string>  $stack
     * @return array<string, string>
     */
    private function buildContentIndex(string $foreignTable, array $stack): array
    {
        $data = $this->collect($foreignTable, [...$stack, $foreignTable]);
        $index = [];
        foreach ($data['rows'] ?? [] as $i => $normalized) {
            $json = json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $index[$data['ids'][$i]] = 'ref:'.substr(hash('sha256', $json), 0, 16);
        }

        return $index;
    }

    /** 主キーが1列ならその列名(複合主キー・主キー無しは null)。 */
    private function primaryKeyColumn(string $table): ?string
    {
        foreach ($this->indexes($table) as $index) {
            if (($index['primary'] ?? false) && count($index['columns']) === 1) {
                return $index['columns'][0];
            }
        }

        return null;
    }

    private function kind(string $typeName): string
    {
        $type = strtolower($typeName);
        if (in_array($type, ['int', 'integer', 'tinyint', 'smallint', 'mediumint', 'bigint', 'boolean', 'bool'], true)) {
            return 'integer';
        }
        if (in_array($type, ['decimal', 'numeric', 'float', 'double', 'real', 'double precision'], true)) {
            return 'decimal';
        }
        if ($type === 'date') {
            return 'date';
        }
        if ($type === 'time') {
            // 時刻だけの列(日付を持たない)。日付を補うと、比べる日によって値が変わるため別の種類にする。
            return 'time';
        }
        if (str_contains($type, 'time')) {
            return 'datetime';
        }
        if (in_array($type, ['json', 'text', 'tinytext', 'mediumtext', 'longtext'], true)) {
            return 'json_or_text';
        }

        return 'string';
    }

    private function normalize(mixed $value, string $kind): string
    {
        if ($value === null) {
            return 'NULL';
        }

        return match ($kind) {
            'integer' => (string) (int) $value,
            'decimal' => $this->normalizeDecimal($value),
            'date' => substr((string) $value, 0, 10),
            'time' => substr((string) $value, 0, 8),
            'datetime' => Carbon::parse((string) $value)->format('Y-m-d H:i:s'),
            'json_or_text' => $this->normalizeJsonOrText((string) $value),
            default => (string) $value,
        };
    }

    private function normalizeDecimal(mixed $value): string
    {
        $text = is_string($value) && preg_match('/^-?\d+(\.\d+)?$/', $value) === 1
            ? $value
            : number_format((float) $value, 10, '.', '');
        if (str_contains($text, '.')) {
            $text = rtrim(rtrim($text, '0'), '.');
        }

        return $text === '-0' || $text === '' ? '0' : $text;
    }

    /** JSONとして読める文字列は、キー順・空白の違いを吸収して書き直す(MySQLのJSON型とSQLiteのTEXTの差)。 */
    private function normalizeJsonOrText(string $value): string
    {
        if ($value === '' || ! in_array($value[0], ['{', '['], true)) {
            return $value;
        }
        $decoded = json_decode($value, true);
        if (! is_array($decoded)) {
            return $value;
        }

        return json_encode($this->sortKeys($decoded), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function sortKeys(array $data): array
    {
        foreach ($data as $key => $item) {
            if (is_array($item)) {
                $data[$key] = $this->sortKeys($item);
            }
        }
        if (! array_is_list($data)) {
            ksort($data);
        }

        return $data;
    }
}
