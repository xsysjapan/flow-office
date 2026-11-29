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
     * このリリースで新設した派生テーブル(休暇の申請の日の子テーブル・ワークフローの対応表・バックオフィスの設定)。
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
        ];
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
