<?php

namespace App\Domain\EventSourcing\Rebuild;

/**
 * 作り直しの前後で、ReadModel の行ごとの違いを求める(診断用。読み取りのみ)。
 *
 * 行の同一性は行ID(1列の主キー、または自動採番の整数主キー)。行IDの無いテーブルは件数だけを比べ、
 * どの行が違うかは出さない。前の行は値を持たず、行全体のハッシュと列ごとのハッシュだけを保持する(違った列の名前を出すため)。
 * 出力にも値は含めず、行ID・列名・件数だけを出す(値はトークン・個人情報を含みうる)。
 */
final class ReadModelRowDiff
{
    /** 種類ごと(追加・消えた・内容が違う)に出す行IDの上限。 */
    public const MAX_IDS = 20;

    private const DIGEST_LENGTH = 16;

    /**
     * 作り直しの前に取る指紋。テーブルが無ければ件数 0 の行IDなし。
     *
     * @return array{count: int, keyed: bool, rows: array<string, array{hash: string, columns: array<string, string>}>}
     */
    public static function snapshot(ReadModelFingerprinter $fingerprinter, string $table): array
    {
        $data = $fingerprinter->identifiedRows($table);
        if ($data === null) {
            return ['count' => 0, 'keyed' => false, 'rows' => []];
        }

        return self::fromRows($data['rows'], $data['ids']);
    }

    /**
     * 正規化した行(列名 => 値)から指紋を作る。ids が null(行IDなし)なら件数だけを持つ。
     *
     * @param  list<array<string, string>>  $rows
     * @param  list<string>|null  $ids  rows と同じ順の行ID
     * @return array{count: int, keyed: bool, rows: array<string, array{hash: string, columns: array<string, string>}>}
     */
    public static function fromRows(array $rows, ?array $ids): array
    {
        $count = count($rows);
        if ($ids === null) {
            return ['count' => $count, 'keyed' => false, 'rows' => []];
        }

        $digests = [];
        foreach ($rows as $i => $row) {
            $digests[(string) $ids[$i]] = self::digest($row);
        }

        return ['count' => $count, 'keyed' => true, 'rows' => $digests];
    }

    /**
     * 作り直しの前後の指紋から、行ごとの違いを求める。
     *
     * @param  array{count: int, keyed: bool, rows: array<string, array{hash: string, columns: array<string, string>}>}  $before
     * @param  array{count: int, keyed: bool, rows: array<string, array{hash: string, columns: array<string, string>}>}  $after
     * @return array{table: string, keyed: bool, before: int, after: int, added: list<string>, removed: list<string>, changed: list<array{id: string, columns: list<string>}>}
     */
    public static function diff(string $table, array $before, array $after): array
    {
        $result = [
            'table' => $table,
            'keyed' => $before['keyed'] && $after['keyed'],
            'before' => $before['count'],
            'after' => $after['count'],
            'added' => [],
            'removed' => [],
            'changed' => [],
        ];
        if (! $result['keyed']) {
            return $result;
        }

        foreach ($after['rows'] as $id => $digest) {
            if (! array_key_exists($id, $before['rows'])) {
                $result['added'][] = (string) $id;

                continue;
            }
            $old = $before['rows'][$id];
            if ($old['hash'] === $digest['hash']) {
                continue;
            }
            $columns = [];
            foreach (array_keys($digest['columns'] + $old['columns']) as $name) {
                if (($old['columns'][$name] ?? null) !== ($digest['columns'][$name] ?? null)) {
                    $columns[] = (string) $name;
                }
            }
            $result['changed'][] = ['id' => (string) $id, 'columns' => $columns];
        }
        foreach (array_keys($before['rows']) as $id) {
            if (! array_key_exists($id, $after['rows'])) {
                $result['removed'][] = (string) $id;
            }
        }

        return $result;
    }

    /**
     * 1つのテーブルの違いを、平易な日本語の1行にする(値は含めない)。
     *
     * @param  array{table: string, keyed: bool, before: int, after: int, added: list<string>, removed: list<string>, changed: list<array{id: string, columns: list<string>}>}  $diff
     */
    public static function describe(array $diff): string
    {
        $table = $diff['table'];
        if (! $diff['keyed']) {
            return "{$table}: 行IDが無いため、どの行が違うかは分かりません(作り直し前 {$diff['before']} 件・後 {$diff['after']} 件)";
        }

        $parts = [];
        if ($diff['added'] !== []) {
            $parts[] = '追加された行 '.count($diff['added']).'件'.self::ids($diff['added']);
        }
        if ($diff['removed'] !== []) {
            $parts[] = '消えた行 '.count($diff['removed']).'件'.self::ids($diff['removed']);
        }
        if ($diff['changed'] !== []) {
            $columns = array_values(array_unique(array_merge(...array_column($diff['changed'], 'columns'))));
            $parts[] = '内容が違う行 '.count($diff['changed']).'件'.self::ids(array_column($diff['changed'], 'id'))
                .'、違った列: '.implode(', ', $columns);
        }
        if ($parts === []) {
            return "{$table}: 行IDで比べた範囲では違いは見つかりませんでした";
        }

        return "{$table}: ".implode('、', $parts);
    }

    /** @param  list<string>  $ids */
    private static function ids(array $ids): string
    {
        $shown = array_slice($ids, 0, self::MAX_IDS);
        $rest = count($ids) - count($shown);

        return '(id: '.implode(', ', $shown).($rest > 0 ? "、ほか{$rest}件" : '').')';
    }

    /**
     * 行の指紋: 行全体のハッシュ(同一性の判定)と、列ごとの短いハッシュ(違った列の名前を出すため)。
     *
     * @param  array<string, string>  $row
     * @return array{hash: string, columns: array<string, string>}
     */
    private static function digest(array $row): array
    {
        ksort($row);
        $columns = [];
        foreach ($row as $name => $value) {
            $columns[$name] = substr(hash('sha256', $value), 0, self::DIGEST_LENGTH);
        }

        return [
            'hash' => hash('sha256', json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)),
            'columns' => $columns,
        ];
    }
}
