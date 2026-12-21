<?php

namespace App\Domain\CompensatoryLeaveAccount\Support;

/**
 * 代休口座の未充当合計(日・分を別々に)を求める副作用のない純粋クラス。残数の表示
 * (残数 = 確定付与の残 + 仮付与の合計 − 未充当合計。下限0)で使う。
 *
 * 対象は取消以外の消化記録。
 * - 承認済み(confirmed): 確定時・再計画時に記録された未充当量(日単位は日数、時間単位は分数)。
 * - 申請中(designated): まだ付与へ充当していないため、消化の全量(日数または分数)を未充当の需要として数える。
 *   承認(確定)されると、充当できた分と未充当の分へ置き換わるため二重に数えない。
 *
 * 入力は消化記録の配列(集約の状態・ReadModelの行のどちらからでも同じ形に変換して渡す)。
 */
final class CompensatoryLeaveUnallocatedTotal
{
    /**
     * @param  iterable<array{confirmed: bool, hourly: bool, usedDays: float, usedMinutes: ?int, unallocatedDays: float, unallocatedMinutes: int}>  $usages  取消以外の消化記録
     * @return array{days: float, minutes: int}
     */
    public static function of(iterable $usages): array
    {
        $days = 0.0;
        $minutes = 0;

        foreach ($usages as $usage) {
            if ($usage['confirmed']) {
                $days += (float) $usage['unallocatedDays'];
                $minutes += (int) $usage['unallocatedMinutes'];
            } elseif ($usage['hourly']) {
                $minutes += (int) $usage['usedMinutes'];
            } else {
                $days += (float) $usage['usedDays'];
            }
        }

        return ['days' => $days, 'minutes' => $minutes];
    }
}
