<?php

namespace App\Queries\Leave;

use App\Domain\CompensatoryLeave\Queries\MyCompensatoryLeaveGrantsQuery;
use App\Domain\CompensatoryLeave\Queries\MyCompensatoryLeaveUnallocatedQuery;
use App\Domain\PaidLeave\Queries\MyPaidLeaveGrantsQuery;
use App\Domain\SpecialLeave\Queries\MySpecialLeaveBalanceQuery;
use App\Models\CompensatoryLeaveGrant;
use App\Models\PaidLeaveGrant;
use App\Models\SpecialLeaveGrant;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

/**
 * 本人の休暇残数(有給・特別休暇・代休)を、各文脈の読み取りQueryを呼んで1つにまとめる休暇横断の合成。
 * 業務の計算・期限判定は各文脈のQuery・LeaveGrantExpiryに任せ、ここでは合計(日・分)の丸めと並べ替えだけを行う。
 * 他の文脈のテーブル・モデルを直接読まない。副作用なし。
 */
final class MyLeaveBalanceComposer
{
    public function __construct(
        private MyPaidLeaveGrantsQuery $paidGrants,
        private MySpecialLeaveBalanceQuery $specialBalance,
        private MyCompensatoryLeaveGrantsQuery $compensatoryGrants,
        private MyCompensatoryLeaveUnallocatedQuery $compensatoryUnallocated,
    ) {}

    /**
     * @return array{
     *     paid: array{total_remaining_days: float, grants: Collection<int, PaidLeaveGrant>},
     *     special: list<array{type_id: string, type_name: string, unit: string, total_remaining_days: float, grants: Collection<int, SpecialLeaveGrant>}>,
     *     compensatory: array{total_remaining_days: float, total_remaining_minutes: int, provisional_remaining_days: float, provisional_remaining_minutes: int, unallocated_days: float, unallocated_minutes: int, grants: Collection<int, CompensatoryLeaveGrant>}
     * }
     */
    public function compose(User $user): array
    {
        $paid = $this->paidGrants->activeGrants($user);

        $specialGrantsByType = $this->specialBalance->activeGrants($user)->groupBy('special_leave_type_id');
        $special = $this->specialBalance->activeTypes()->map(function ($type) use ($specialGrantsByType) {
            $grants = $specialGrantsByType->get($type->id, new Collection);

            return [
                'type_id' => $type->id,
                'type_name' => $type->name,
                // 特別休暇の付与は日数で持つ(種別には単位の列が無い。時間休の申請も日数に換算して消化する)。
                'unit' => 'day',
                'total_remaining_days' => $this->sumDays($grants, 'remaining_days'),
                'grants' => $grants,
            ];
        })->values()->all();

        $compensatory = $this->compensatoryGrants->activeGrants($user);
        // 代休の仮付与(月次提出まで消化できない分)。合計には含めたまま、内訳として示す。
        $provisionalCompensatory = $compensatory->filter(fn (CompensatoryLeaveGrant $grant) => $grant->isProvisional());
        // 代休の未充当の消化(申請中の全量・承認済みで充当できなかった分)。付与へ個別には割り当てず、口座全体で差し引く。
        $unallocated = $this->compensatoryUnallocated->totalFor($user);
        $compensatoryDays = $this->sumDays($compensatory, 'remaining_days');
        $compensatoryMinutes = (int) $compensatory->sum(fn ($grant) => (int) $grant->remaining_minutes);
        $provisionalDays = $this->sumDays($provisionalCompensatory, 'remaining_days');
        $provisionalMinutes = (int) $provisionalCompensatory->sum(fn ($grant) => (int) $grant->remaining_minutes);

        return [
            'paid' => [
                'total_remaining_days' => $this->sumDays($paid, 'remaining_days'),
                'grants' => $paid,
            ],
            'special' => $special,
            'compensatory' => [
                // 残数 = 確定付与の残 + 仮付与の合計 − 未充当合計(日・分とも下限0)。
                'total_remaining_days' => max(0.0, round($compensatoryDays - $unallocated['days'], 1)),
                'total_remaining_minutes' => max(0, $compensatoryMinutes - $unallocated['minutes']),
                // 仮付与の残数 = 仮付与の合計 − 未充当合計(下限0)。
                'provisional_remaining_days' => max(0.0, round($provisionalDays - $unallocated['days'], 1)),
                'provisional_remaining_minutes' => max(0, $provisionalMinutes - $unallocated['minutes']),
                // 未充当の消化の合計(申請中の全量・承認済みで充当できなかった分。取消以外)。残数から差し引いた分。
                'unallocated_days' => round($unallocated['days'], 1),
                'unallocated_minutes' => $unallocated['minutes'],
                'grants' => $compensatory,
            ],
        ];
    }

    /**
     * 小数1桁の値の合計。浮動小数の加算誤差を出さないため、合計を小数1桁に丸める。
     */
    private function sumDays(Collection $grants, string $column): float
    {
        return round($grants->sum(fn ($grant) => (float) $grant->{$column}), 1);
    }
}
