<?php

namespace App\Domain\EventSourcing\Rebuild;

use Illuminate\Support\Facades\DB;

/**
 * 特別休暇の種別の移行の検証に使う、種別IDを持つ表の内容の署名(表 => ソート済みの行の文字列)。
 *
 * 種別のIDを旧い連番から uuid5 へ読み替えた内容を作る(`$map`。旧ID => uuid5)。`$preserved` の表は、作り直さず保持するので
 * 読み替えない(移行の前の内容のまま)。`created_at`・`updated_at`(更新の履歴が無く発生時刻の決め方に依る)と、
 * 連番の主キー(`id`・作り直しで変わりうる)は比べない。
 */
final class SpecialLeaveTypeSignatures
{
    /** 種別IDを持つ表(検証の対象)。 */
    public const TABLES = [
        'special_leave_types',
        'special_leave_grant_rules',
        'special_leave_requests',
        'special_leave_grants',
        'attendance_special_leave_shortages',
        'attendance_day_leaves',
        'workflow_requests',
    ];

    private const IGNORED_COLUMNS = ['created_at', 'updated_at'];

    /**
     * @param  array<string, string>  $map  旧ID => uuid5
     * @param  list<string>  $preserved  読み替えない表
     * @return array<string, list<string>>
     */
    public static function capture(array $map, array $preserved = []): array
    {
        $result = [];
        foreach (self::TABLES as $table) {
            $result[$table] = [];
            foreach (DB::table($table)->get() as $row) {
                $result[$table][] = self::line($table, (array) $row, in_array($table, $preserved, true) ? [] : $map);
            }
            sort($result[$table]);
        }

        return $result;
    }

    /**
     * 申請の本体(JSON)の `special_leave_type_id` を読み替え、鍵の順を正規化して返す(旧い形式でも新しい形式でも同じ文字列になるように)。
     *
     * @param  array<string, string>  $map
     */
    private static function formData(string $json, array $map): string
    {
        $data = json_decode($json, true);
        if (! is_array($data)) {
            return $json;
        }
        $type = $data['special_leave_type_id'] ?? null;
        if (SpecialLeaveTypeIds::isLegacyNumber($type) && isset($map[(string) $type])) {
            $data['special_leave_type_id'] = $map[(string) $type];
        }

        return json_encode(self::sortKeys($data), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private static function sortKeys(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        ksort($value);

        return array_map(fn (mixed $item) => self::sortKeys($item), $value);
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, string>  $map
     */
    private static function line(string $table, array $row, array $map): string
    {
        $values = [];
        foreach ($row as $column => $value) {
            if (in_array($column, self::IGNORED_COLUMNS, true)) {
                continue;
            }
            // 連番の主キー(attendance_day_leaves の id)は作り直しで変わりうるので比べない。
            if ($column === 'id' && is_int($value)) {
                continue;
            }
            // 申請の本体(JSON)の中の種別ID(特別休暇の申請の form_data)も読み替える。JSONは鍵の順を正規化して比べる。
            if ($table === 'workflow_requests' && $column === 'form_data' && is_string($value)) {
                $value = self::formData($value, $map);
            }
            $isTypeColumn = $column === 'special_leave_type_id' || ($table === 'special_leave_types' && $column === 'id');
            if ($isTypeColumn && SpecialLeaveTypeIds::isLegacyNumber($value) && isset($map[(string) $value])) {
                $value = $map[(string) $value];
            }
            $values[$column] = $value;
        }
        ksort($values);

        return json_encode([$table => $values], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
