<?php

namespace App\Domain\PaidLeaveSchedule\Support;

/**
 * 法定付与表の版の採番(旧 PaidLeaveController::nextGrantPolicyVersion と同じ規則)。
 * `v<数値>`形式の最大値+1。そうした版が無ければ、版の数+1 を `v<数>` にする。
 */
final class GrantPolicyVersion
{
    /**
     * @param  list<string>  $versions  既に公開された版(重複を含んでよい)
     */
    public static function next(array $versions): string
    {
        $versions = array_values(array_unique($versions));

        $maxNumber = 0;
        foreach ($versions as $version) {
            if (preg_match('/^v(\d+)$/', (string) $version, $matches) === 1) {
                $maxNumber = max($maxNumber, (int) $matches[1]);
            }
        }

        if ($maxNumber > 0) {
            return 'v'.($maxNumber + 1);
        }

        return 'v'.(count($versions) + 1);
    }
}
