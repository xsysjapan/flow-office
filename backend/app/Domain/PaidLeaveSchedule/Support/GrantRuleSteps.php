<?php

namespace App\Domain\PaidLeaveSchedule\Support;

use App\Models\PaidLeaveGrantPolicy;
use App\Models\PaidLeaveGrantRuleStep;
use App\Models\PaidLeaveProportionalGrantPolicy;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * 付与ルールの段(付与日数の表)の検査(docs/changesets/20261128-grant-rules-events 論点2)。
 * 旧 PaidLeaveController から移した。エラーの文言・キーは従来と同じ。
 *
 * - 同じ区分の中で継続勤務月数が重複しない
 * - 法定の最低日数を下回らない(最新有効版の法定表。上回る内容は無制限に許可する)
 */
final class GrantRuleSteps
{
    /**
     * 区分の既定値を補い、行の順に並べ、区分×継続勤務月数の重複を拒否する。
     *
     * @param  array<int|string, array<string, mixed>>  $steps
     * @return list<array{grant_category: string, continuous_service_months: int, grant_days: int}>
     */
    public static function normalize(array $steps): array
    {
        $normalized = [];
        $seen = [];

        // validate()の返す配列はキーの順序が入力どおりとは限らないので、行の順に並べてから見る。
        ksort($steps);

        foreach ($steps as $index => $step) {
            $category = $step['grant_category'] ?? PaidLeaveGrantRuleStep::CATEGORY_NORMAL;
            $months = (int) $step['continuous_service_months'];
            $key = $category.'|'.$months;

            if (isset($seen[$key])) {
                throw ValidationException::withMessages([
                    "steps.{$index}.continuous_service_months" => ['同じ区分の付与日数の表に、継続勤務月数が重複しています。'],
                ]);
            }

            $seen[$key] = true;
            $normalized[] = [
                'grant_category' => $category,
                'continuous_service_months' => $months,
                'grant_days' => (int) $step['grant_days'],
            ];
        }

        return $normalized;
    }

    /**
     * 行の区分に対応する法定表(normal=通常付与表、proportional_N=比例付与表の週N日)で最低日数を照合する。
     * 表に該当が無い行は照合しない。
     *
     * @param  list<array{grant_category: string, continuous_service_months: int, grant_days: int|float}>  $steps
     */
    public static function assertNotBelowStatutoryMinimum(array $steps): void
    {
        $errors = [];

        foreach ($steps as $index => $step) {
            $minimum = self::statutoryMinimumGrantDays($step['grant_category'], (int) $step['continuous_service_months']);

            if ($minimum !== null && (float) $step['grant_days'] < $minimum) {
                $label = self::grantCategoryLabel($step['grant_category']);
                $errors["steps.{$index}.grant_days"] = ["{$label}の継続勤務{$step['continuous_service_months']}か月時点の法定最低付与日数({$minimum}日)を下回っています。"];
            }
        }

        if ($errors !== []) {
            $validator = Validator::make([], []);
            foreach ($errors as $field => $messages) {
                foreach ($messages as $message) {
                    $validator->errors()->add($field, $message);
                }
            }
            throw new ValidationException($validator);
        }
    }

    private static function grantCategoryLabel(string $grantCategory): string
    {
        return $grantCategory === PaidLeaveGrantRuleStep::CATEGORY_NORMAL
            ? '通常'
            : '週'.substr($grantCategory, strlen('proportional_')).'日';
    }

    /**
     * 区分・継続勤務月数に対する法定最低付与日数(最新有効versionの法定表)。表に該当が無ければnull。
     */
    private static function statutoryMinimumGrantDays(string $grantCategory, int $continuousServiceMonths): ?float
    {
        if ($grantCategory === PaidLeaveGrantRuleStep::CATEGORY_NORMAL) {
            return PaidLeaveGrantPolicy::grantDaysFor(
                $continuousServiceMonths,
                PaidLeaveGrantPolicy::latestVersion() ?? 'v1',
            );
        }

        return PaidLeaveProportionalGrantPolicy::grantDaysFor(
            substr($grantCategory, strlen('proportional_')),
            $continuousServiceMonths,
            PaidLeaveProportionalGrantPolicy::latestVersion() ?? 'v1',
        );
    }
}
