<?php

namespace App\Domain\Leave\Support;

use App\Domain\EventSourcing\Exceptions\DomainRuleException;
use App\Models\PaidLeaveType;

/**
 * 休暇申請(有給・特別休暇・代休)の日の一覧の規則(休暇申請文脈の業務ルール。UI・DBに依存しない純粋な判定)。
 *
 * - 日はY-m-d。1日以上。重複は拒否。昇順に並べ替えて正規化する。
 * - 2日以上の申請は全日(full)だけ。1日の申請は全日・半日・時間休(今までどおり)。
 */
final class LeaveRequestDates
{
    /**
     * 1回の申請で指定できる日数の上限(勤務日の件数。ユーザー決定の40日)。
     * 有給・特別休暇・代休の全入口(Controller・ワークフローの下書き経由のReactor)が通るここに置く。
     */
    public const MAX_DATES = 40;

    /**
     * 日の一覧を検証して昇順に正規化する。
     *
     * @param  list<string>  $dates
     * @return list<string>
     *
     * @throws DomainRuleException 空・上限超過・不正な形式・重複・2日以上で全日以外の取得単位
     */
    public static function normalize(array $dates, string $leaveType): array
    {
        if ($dates === []) {
            throw new DomainRuleException('申請する日を1日以上指定してください。');
        }

        if (count($dates) > self::MAX_DATES) {
            throw new DomainRuleException('一度に申請できるのは'.self::MAX_DATES.'日までです。');
        }

        foreach ($dates as $date) {
            if (! is_string($date) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
                throw new DomainRuleException('申請する日はY-m-d形式で指定してください。');
            }
        }

        if (count(array_unique($dates)) !== count($dates)) {
            throw new DomainRuleException('申請する日が重複しています。');
        }

        if (count($dates) > 1 && $leaveType !== PaidLeaveType::FULL) {
            throw new DomainRuleException('2日以上の申請は全日のみ指定できます。');
        }

        sort($dates);

        return array_values($dates);
    }

    /**
     * 入力(API本文・ワークフローの下書きのformData)から日の一覧を取り出す。`dates`があればそれ、無ければ
     * 互換のため`target_date`(1日)を`[target_date]`として扱う。どちらも無ければ空(normalizeが拒否する)。
     *
     * @param  array<string, mixed>  $input
     * @return list<string>
     */
    public static function fromInput(array $input): array
    {
        $dates = $input['dates'] ?? null;
        if (is_array($dates) && $dates !== []) {
            return array_values(array_map(static fn ($date): string => (string) $date, $dates));
        }

        $targetDate = $input['target_date'] ?? null;

        return is_string($targetDate) && $targetDate !== '' ? [$targetDate] : [];
    }

    /**
     * ワークフローの件名などに使う日の表示。1日は「Y-m-d」、2日以上は「最初の日〜最後の日(N日)」。
     *
     * @param  list<string>  $dates
     */
    public static function label(array $dates): string
    {
        sort($dates);

        if (count($dates) <= 1) {
            return $dates[0] ?? '';
        }

        return $dates[0].'〜'.$dates[count($dates) - 1].'('.count($dates).'日)';
    }
}
