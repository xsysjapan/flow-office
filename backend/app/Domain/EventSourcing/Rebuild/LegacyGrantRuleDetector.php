<?php

namespace App\Domain\EventSourcing\Rebuild;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 親のイベントが無い旧形式の付与ルール・付与表の行の件数(docs/changesets/20261128-grant-rules-events 論点3b)。読み取りのみ。
 *
 * 対象は、有給の付与ルール(`paid_leave_grant_rules`)・特別休暇の付与ルール(`special_leave_grant_rules`)のうち、
 * その集約(`aggregate_uuid`=行のID)の作成のイベントが無い行、有給の法定の付与表(通常・比例)の版のうち、版の公開のイベントが無い行。
 * 子の段は親の判定で一緒に扱う。件数が0でない間は、作り直すと付与ルール・付与表が消えて戻らないため、`ReadModelRebuilder::rebuild()`が拒否する。
 * 移行(`events:backfill-grant-rules`)だけが、イベントを書いたあとに作り直す。
 */
final class LegacyGrantRuleDetector implements LegacyDataDetector
{
    public const COMMAND = 'events:backfill-grant-rules';

    public const PAID_RULE_CREATED = 'paid_leave_grant_rule.created';

    public const SPECIAL_RULE_CREATED = 'special_leave_grant_rule.created';

    public const PAID_POLICY_PUBLISHED = 'paid_leave_grant_policy.version_published';

    public const PROPORTIONAL_POLICY_PUBLISHED = 'paid_leave_proportional_grant_policy.version_published';

    /** @return array{paid_rules: int, special_rules: int, policy_rows: int, proportional_policy_rows: int} */
    public function counts(): array
    {
        return [
            'paid_rules' => count($this->legacyPaidRules()),
            'special_rules' => count($this->legacySpecialRules()),
            'policy_rows' => count($this->legacyPolicyRows()),
            'proportional_policy_rows' => count($this->legacyProportionalPolicyRows()),
        ];
    }

    public function count(): int
    {
        return array_sum($this->counts());
    }

    public function isDestructive(): bool
    {
        return true;
    }

    /** @return list<string> */
    public function tables(): array
    {
        return ['paid_leave_grant_rules', 'paid_leave_grant_rule_steps', 'paid_leave_grant_policies', 'paid_leave_proportional_grant_policies', 'special_leave_grant_rules', 'special_leave_grant_rule_steps'];
    }

    public function commandName(): string
    {
        return self::COMMAND;
    }

    public function rejectionMessage(int $count): string
    {
        return self::message($count);
    }

    /**
     * 親のイベントが無い有給の付与ルール(旧い整数のID)。IDの数値の順。
     *
     * @return list<object{id: string, name: string, work_style_id: ?string, min_attendance_rate: int, first_grant_after_months: int, grant_cycle_months: int, grant_cycle_type: string, is_active: bool, created_at: string}>
     */
    public function legacyPaidRules(): array
    {
        if (! Schema::hasTable('paid_leave_grant_rules')) {
            return [];
        }

        return $this->sortedByNumericId(DB::table('paid_leave_grant_rules')
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('stored_events')
                ->whereColumn('stored_events.aggregate_uuid', 'paid_leave_grant_rules.id')
                ->where('stored_events.event_class', self::PAID_RULE_CREATED))
            ->get()->all());
    }

    /**
     * 親のイベントが無い特別休暇の付与ルール(旧い整数のID)。IDの数値の順。
     *
     * @return list<object>
     */
    public function legacySpecialRules(): array
    {
        if (! Schema::hasTable('special_leave_grant_rules')) {
            return [];
        }

        return $this->sortedByNumericId(DB::table('special_leave_grant_rules')
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('stored_events')
                ->whereColumn('stored_events.aggregate_uuid', 'special_leave_grant_rules.id')
                ->where('stored_events.event_class', self::SPECIAL_RULE_CREATED))
            ->get()->all());
    }

    /**
     * 版のイベントが無い有給の法定の付与表(通常)の行。
     *
     * @return list<object>
     */
    public function legacyPolicyRows(): array
    {
        return $this->rowsOfVersionsWithoutEvent('paid_leave_grant_policies', self::PAID_POLICY_PUBLISHED);
    }

    /**
     * 版のイベントが無い有給の法定の付与表(比例)の行。
     *
     * @return list<object>
     */
    public function legacyProportionalPolicyRows(): array
    {
        return $this->rowsOfVersionsWithoutEvent('paid_leave_proportional_grant_policies', self::PROPORTIONAL_POLICY_PUBLISHED);
    }

    public static function message(int $count): string
    {
        return "旧形式の付与ルール・付与表(親のイベントが無い行)が{$count}件あります。作り直すと付与ルール・付与表が消えて戻らないため拒否します。"
            .'先に運用コマンド『付与ルール・付与表のイベント化』('.self::COMMAND.')を試し実行し、本実行してください。';
    }

    /**
     * @param  list<object>  $rows
     * @return list<object>
     */
    private function sortedByNumericId(array $rows): array
    {
        usort($rows, fn (object $a, object $b) => (int) $a->id <=> (int) $b->id);

        return $rows;
    }

    /**
     * 版(`version`)のイベントが無い行。版の公開のイベントの`version`は、イベントの本体(JSON)から読む(DBのJSON関数の差を避けるため)。
     *
     * @return list<object>
     */
    private function rowsOfVersionsWithoutEvent(string $table, string $eventClass): array
    {
        if (! Schema::hasTable($table)) {
            return [];
        }

        $published = [];
        foreach (DB::table('stored_events')->where('event_class', $eventClass)->pluck('event_properties') as $json) {
            $published[(string) (json_decode((string) $json, true)['version'] ?? '')] = true;
        }

        return array_values(array_filter(
            DB::table($table)->orderBy('id')->get()->all(),
            fn (object $row) => ! isset($published[(string) $row->version]),
        ));
    }
}
