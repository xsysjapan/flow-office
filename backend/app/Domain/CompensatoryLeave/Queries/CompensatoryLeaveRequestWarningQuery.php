<?php

namespace App\Domain\CompensatoryLeave\Queries;

use App\Models\CompensatoryLeaveGrant;
use App\Models\CompensatoryLeaveGrantStatus;
use App\Models\PaidLeaveType;
use App\Models\User;

/**
 * 代休の申請の保存後に、申請の利用日に使える確定付与が足りず未充当になる見込みかを判定する読み取り(仕様 決定9)。
 * 申請は拒否しない。警告文を返すだけで、申請APIの応答の`warnings`になる。
 *
 * 判定(申請の単位ごと。時間単位=分、それ以外=日):
 * - 利用日に使える確定付与の残 = 確定済み(draft・取消を除く)・同じ単位・利用日時点で期限内(expires_on が null、または利用日以降)の残数。
 *   申請の各日のうち最も少ない値を使う(日ごとに警告せず、申請全体で1件)。
 * - 需要 = 取消以外の消化の未充当合計(申請中は全量・承認済みは未充当量。今回の申請を含む。`MyCompensatoryLeaveUnallocatedQuery`)。
 * - 利用日に使える確定付与の残 < 需要 なら警告を1件返す。
 *
 * 代休文脈のテーブル(compensatory_leave_grants・compensatory_leave_usages)の読み取りのみ行う。副作用なし。
 */
final class CompensatoryLeaveRequestWarningQuery
{
    public const SHORTAGE_MESSAGE = '使える確定済みの付与が足りないため、未充当として申請されます。休日出勤した月の月次勤怠を提出すると充当されます。';

    public function __construct(private readonly MyCompensatoryLeaveUnallocatedQuery $unallocated) {}

    /**
     * @param  list<string>  $dates  申請する日(Y-m-d)
     * @return list<string> 警告文(無ければ空配列)
     */
    public function warningsFor(User $user, array $dates, string $leaveType): array
    {
        if ($dates === []) {
            return [];
        }

        $hourly = $leaveType === PaidLeaveType::HOURLY;

        $demand = $this->unallocated->totalFor($user);
        $demandAmount = $hourly ? (float) $demand['minutes'] : (float) $demand['days'];

        $usableAmount = null;

        foreach ($dates as $date) {
            $amount = $this->usableConfirmedAmountOn($user, $date, $hourly);

            $usableAmount = $usableAmount === null ? $amount : min($usableAmount, $amount);
        }

        if (round((float) $usableAmount, 2) >= round($demandAmount, 2)) {
            return [];
        }

        return [self::SHORTAGE_MESSAGE];
    }

    /**
     * 指定日に使える確定済みの付与の残(時間単位は分、それ以外は日)。
     */
    private function usableConfirmedAmountOn(User $user, string $date, bool $hourly): float
    {
        $grants = CompensatoryLeaveGrant::query()
            ->where('user_id', $user->id)
            ->where('status', CompensatoryLeaveGrantStatus::CONFIRMED)
            ->where(fn ($query) => $query->whereNull('expires_on')->orWhereDate('expires_on', '>=', $date))
            ->when(
                $hourly,
                fn ($query) => $query->whereNotNull('granted_minutes'),
                fn ($query) => $query->whereNull('granted_minutes'),
            )
            ->get(['remaining_days', 'remaining_minutes']);

        if ($hourly) {
            return (float) $grants->sum(fn (CompensatoryLeaveGrant $grant) => (int) $grant->remaining_minutes);
        }

        return round((float) $grants->sum(fn (CompensatoryLeaveGrant $grant) => (float) $grant->remaining_days), 1);
    }
}
