<?php

namespace App\Domain\EventSourcing\Rebuild;

/**
 * リリース移行(`events:migrate-release`)の作り直しで、変わってよい表と、その検査の種類
 * (docs/changesets/20261129-migration-review-fixes 論点4)。
 *
 * - `empty_before`: このリリースで新設した派生テーブル。作り直す前が0行なら変わってよい(作り直しで初めて埋まる)。
 *   新設の表の一覧は `CREATED_SINCE` 以降のマイグレーションの `create` と一致する(テストで突き合わせる)。
 * - `id_only`: 行のIDの列以外が一致すること(`company_calendar_day_sources`。高2の修正で行IDの作り方が変わるため、IDだけが変わる)。
 * - `declared`: docs/27 3.11 の手順2で変わると書かれた休暇ビュー・出勤率の表。作り直しの前後で行数が一致すること(件数の突き合わせ)。
 *
 * 各段が許可する表(`allowedChanged`)の和と合わせ、どちらにも当たらない表が変わっていれば違反にする。
 */
final class ReleaseReadModelChanges
{
    public const EMPTY_BEFORE = 'empty_before';

    public const ID_ONLY = 'id_only';

    public const DECLARED = 'declared';

    /** 新設の派生テーブルを洗う migration の範囲(このリリースのマイグレーションの最初の日付。ファイル名の接頭辞)。 */
    public const CREATED_SINCE = '2026_11_28';

    public const CALENDAR_SOURCES = 'company_calendar_day_sources';

    /** @return array<string, string> 表 => 検査の種類 */
    public static function kinds(): array
    {
        $kinds = [];
        foreach (self::emptyBeforeTables() as $table) {
            $kinds[$table] = self::EMPTY_BEFORE;
        }
        $kinds[self::CALENDAR_SOURCES] = self::ID_ONLY;
        foreach (['attendance_day_leaves', 'leave_attendance_rate_leaves', 'special_leave_attendance_rate_leaves'] as $table) {
            $kinds[$table] = self::DECLARED;
        }

        return $kinds;
    }

    /**
     * このリリースで新設した派生テーブル(休暇の申請の日の子テーブル・ワークフローの対応表・バックオフィスの設定・勤怠の振替休日ビュー)。
     *
     * @return list<string>
     */
    public static function emptyBeforeTables(): array
    {
        return [
            'paid_leave_request_days',
            'special_leave_request_days',
            'compensatory_leave_request_days',
            'expense_claim_workflow_links',
            'shift_swap_workflow_links',
            'attendance_month_workflow_links',
            'attendance_confirmation_revert_workflow_links',
            'asset_loan_workflow_links',
            'backoffice_workflow_task_settings',
            'attendance_shift_swap_requests',
        ];
    }

    /**
     * 孤児行(イベントから導出できない行。作り直しで消える)を除いて、表の比較に直す(論点1)。
     *
     * 孤児の無い表と、許可された表(段の検証に任せる)はそのまま返す。それ以外の孤児のある表は、
     * 作り直し前の行数から孤児を引き、内容は孤児を除いたハッシュで比べる。行数の減少が孤児の数と一致しなければ違反にする。
     *
     * @param  list<array{table: string, before: int, after: int, changed: bool}>  $rows  作り直しの要約(表ごと。before は孤児を含む)
     * @param  array<string, int>  $orphans  作り直し前の孤児行の数(表 => 数。0の表は無い)
     * @param  array<string, string>  $orphanFreeBefore  作り直し前の、孤児を除いた内容のハッシュ(表 => hash)
     * @param  array<string, string>  $after  作り直し後の内容のハッシュ(表 => hash)
     * @param  list<string>  $allowedChanged
     * @return array{rows: list<array{table: string, before: int, after: int, changed: bool}>, violations: list<string>}
     */
    public static function excludeOrphans(array $rows, array $orphans, array $orphanFreeBefore, array $after, array $allowedChanged): array
    {
        $result = [];
        $violations = [];
        foreach ($rows as $row) {
            $table = $row['table'];
            $orphan = $orphans[$table] ?? 0;
            if ($orphan === 0 || in_array($table, $allowedChanged, true)) {
                $result[] = $row;

                continue;
            }
            if ($row['before'] - $row['after'] !== $orphan) {
                $violations[] = "{$table}: 孤児{$orphan}行を除いても行数が一致しません(作り直し前{$row['before']}行・後{$row['after']}行)。";
            }
            $result[] = [
                'table' => $table,
                'before' => $row['before'] - $orphan,
                'after' => $row['after'],
                'changed' => ($orphanFreeBefore[$table] ?? null) !== ($after[$table] ?? null),
            ];
        }

        return ['rows' => $result, 'violations' => $violations];
    }

    /**
     * 違反の一覧(空なら合格)。
     *
     * @param  list<array{table: string, before: int, after: int, changed: bool}>  $rows  作り直しの要約(表ごと)
     * @param  list<string>  $allowedChanged  各段が許可する表の和
     * @param  array<string, bool>  $idOnlyEqual  id_only の表 => 行IDの列以外が作り直しの前後で一致したか
     * @return list<string>
     */
    public static function violations(array $rows, array $allowedChanged, array $idOnlyEqual): array
    {
        $kinds = self::kinds();
        $violations = [];
        foreach ($rows as $row) {
            $table = $row['table'];
            $kind = $kinds[$table] ?? null;

            if ($kind === self::DECLARED && $row['before'] !== $row['after']) {
                $violations[] = "{$table}: 作り直しの前後で件数が一致しません({$row['before']} -> {$row['after']})。";

                continue;
            }
            if (! $row['changed'] || in_array($table, $allowedChanged, true) || $kind === self::DECLARED) {
                continue;
            }
            if ($kind === self::EMPTY_BEFORE) {
                if ($row['before'] !== 0) {
                    $violations[] = "{$table}: 新設の表ですが、作り直す前に{$row['before']}行あり、変わりました。";
                }

                continue;
            }
            if ($kind === self::ID_ONLY) {
                if (($idOnlyEqual[$table] ?? false) !== true) {
                    $violations[] = "{$table}: 行IDの列以外が変わりました。";
                }

                continue;
            }
            $violations[] = "{$table}: 許可されていない表が変わりました。";
        }

        return $violations;
    }
}
