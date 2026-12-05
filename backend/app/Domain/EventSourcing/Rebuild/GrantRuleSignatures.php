<?php

namespace App\Domain\EventSourcing\Rebuild;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 付与ルール・付与表の6つの表の内容を、比較用の文字列の一覧にする(docs/changesets/20261128-grant-rules-events 論点3b の検証)。読み取りのみ。
 *
 * 旧い整数のIDは、移行の対応(旧ID → uuid5)で新しいIDに読み替えてから比べる(`$paidMap`・`$specialMap`)。
 * 比べる列: 内容の列すべて。時刻は、ルールの`created_at`(イベントの発生時刻。有給・特別休暇とも)と表の効力の開始日だけ。
 * 有給の表の行の`created_at`は、版ごとに1つの時刻(版の公開のイベント)から作るため比べない(旧い行の時刻が行ごとに違うことがあるため)。
 * 行の順序・自動採番の主キーには依らない(文字列をソートしてから比べる)。
 */
final class GrantRuleSignatures
{
    /** 特別休暇の付与ルールの表(種別の移行と両方が関わるため、比べるのは付与ルールの移行の期待値)。 */
    public const SPECIAL_RULE_TABLE = 'special_leave_grant_rules';

    public const TABLES = [
        'paid_leave_grant_rules',
        'paid_leave_grant_rule_steps',
        'paid_leave_grant_policies',
        'paid_leave_proportional_grant_policies',
        'special_leave_grant_rules',
        'special_leave_grant_rule_steps',
    ];

    /**
     * @param  array<string, string>  $paidMap  旧ID => 新しいID(有給のルール)
     * @param  array<string, string>  $specialMap  旧ID => 新しいID(特別休暇のルール)
     * @param  ?array<string, string>  $typeMap  特別休暇の種別の旧ID => uuid5(期待値を作るとき。nullなら、今のDBの移行済みの状態で読み替える)
     * @return array<string, list<string>> 表 => ソート済みの行の文字列
     */
    public static function capture(array $paidMap = [], array $specialMap = [], ?array $typeMap = null): array
    {
        $result = [];
        foreach (self::TABLES as $table) {
            $result[$table] = [];
            if (! Schema::hasTable($table)) {
                continue;
            }
            $rows = DB::table($table)->get();
            foreach ($rows as $row) {
                $result[$table][] = self::line($table, (array) $row, $paidMap, $specialMap, $typeMap);
            }
            sort($result[$table]);
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, string>  $paidMap
     * @param  array<string, string>  $specialMap
     */
    private static function line(string $table, array $row, array $paidMap, array $specialMap, ?array $typeMap): string
    {
        $values = match ($table) {
            'paid_leave_grant_rules' => [self::key($row['id'], $paidMap), $row['name'], $row['work_style_id'] ?? '', (int) $row['min_attendance_rate'], (int) $row['first_grant_after_months'], (int) $row['grant_cycle_months'], $row['grant_cycle_type'], (int) (bool) $row['is_active'], self::time($row['created_at'])],
            'paid_leave_grant_rule_steps' => [self::key($row['rule_id'], $paidMap), $row['grant_category'], (int) $row['continuous_service_months'], (int) $row['grant_days']],
            'paid_leave_grant_policies' => [$row['version'], (int) $row['continuous_service_months'], self::days($row['grant_days']), self::date($row['effective_from']), (int) (bool) $row['is_active']],
            'paid_leave_proportional_grant_policies' => [$row['version'], $row['weekly_scheduled_days_category'], (int) $row['continuous_service_months'], self::days($row['grant_days']), self::date($row['effective_from']), (int) (bool) $row['is_active']],
            'special_leave_grant_rules' => [self::key($row['id'], $specialMap), self::typeId($row['special_leave_type_id'], $typeMap), $row['name'], $row['work_style_id'] ?? '', (int) $row['min_attendance_rate'], (int) $row['first_grant_after_months'], (int) $row['grant_cycle_months'], $row['expires_after_months'] === null ? '' : (int) $row['expires_after_months'], (int) (bool) $row['is_active'], self::time($row['created_at'])],
            'special_leave_grant_rule_steps' => [self::key($row['rule_id'], $specialMap), (int) $row['continuous_service_months'], (int) $row['grant_days']],
        };

        return json_encode($values, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /** @param  ?array<string, string>  $typeMap */
    private static function typeId(mixed $id, ?array $typeMap): string
    {
        $id = (string) $id;
        if ($typeMap === null) {
            return SpecialLeaveTypeIds::resolve($id);
        }

        return $typeMap[$id] ?? $id;
    }

    /** @param  array<string, string>  $map */
    private static function key(mixed $id, array $map): string
    {
        $id = (string) $id;

        return $map[$id] ?? $id;
    }

    private static function time(mixed $value): string
    {
        return CarbonImmutable::parse((string) $value)->format('Y-m-d H:i:s');
    }

    private static function date(mixed $value): string
    {
        return $value === null ? '' : substr((string) $value, 0, 10);
    }

    private static function days(mixed $value): string
    {
        return number_format((float) $value, 4, '.', '');
    }
}
