<?php

namespace App\Domain\PaidLeaveSchedule\Support;

use App\Models\PaidLeaveGrantRule;
use Illuminate\Validation\ValidationException;

/**
 * 同じ勤務形態に有効な付与ルールを複数持てないことを確かめる(docs/changesets/20261128-grant-rules-events 論点1)。
 * `PaidLeaveGrantRuleResolver`は作成時刻の順で選ぶため、同じ勤務形態に複数の有効なルールがあると選ばれる順に依存してしまう。
 *
 * 全社のルール(勤務形態がnull)は対象外(従来どおり複数持てる。全社のルールの扱いは変更セットの報告を参照)。
 */
final class ActiveGrantRuleUniqueness
{
    public static function assertUnique(?string $workStyleId, ?string $exceptRuleId): void
    {
        if ($workStyleId === null) {
            return;
        }

        $exists = PaidLeaveGrantRule::query()
            ->where('work_style_id', $workStyleId)
            ->where('is_active', true)
            ->when($exceptRuleId !== null, fn ($query) => $query->where('id', '!=', $exceptRuleId))
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages([
                'work_style_id' => ['同じ勤務形態の有効な付与ルールが既にあります。'],
            ]);
        }
    }
}
