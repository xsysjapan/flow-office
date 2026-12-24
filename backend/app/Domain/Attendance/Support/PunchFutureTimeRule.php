<?php

namespace App\Domain\Attendance\Support;

use App\Domain\EventSourcing\Exceptions\DomainRuleException;
use Illuminate\Support\Carbon;

/**
 * 利用者が指定した打刻時刻(is_time_specified=true)の未来時刻を拒否する(変更セット 20261224-punch-time-specified 決定7)。
 * 許容は現在時刻+5分まで(端末の時計のずれ・入力の誤差を吸収する)。オフセット付きの日時は絶対時刻で比較する。
 * 押した瞬間の時刻(/attendance/*・端末・system・オフライン再送)には適用しない。
 */
final class PunchFutureTimeRule
{
    public const TOLERANCE_MINUTES = 5;

    public const MESSAGE = '未来の時刻は指定できません。';

    /**
     * @param  Carbon|null  $now  判定の基準時刻(テストで固定できるように引数で渡す。null は現在時刻)
     *
     * @throws DomainRuleException
     */
    public static function assertNotFuture(string $punchedAt, ?Carbon $now = null): void
    {
        $now ??= Carbon::now();
        $limit = $now->copy()->addMinutes(self::TOLERANCE_MINUTES);

        if (Carbon::parse($punchedAt)->greaterThan($limit)) {
            throw new DomainRuleException(self::MESSAGE);
        }
    }
}
