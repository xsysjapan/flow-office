<?php

namespace Database\Seeders;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\PaidLeaveSchedule\Commands\PublishPaidLeaveGrantPolicyVersion;
use App\Domain\PaidLeaveSchedule\Commands\PublishProportionalGrantPolicyVersion;
use App\Models\PaidLeaveGrantExpiryPolicy;
use App\Models\PaidLeaveGrantPolicy;
use App\Models\PaidLeaveProportionalGrantPolicy;
use Illuminate\Database\Seeder;

/**
 * 通常付与表・比例付与表の法定値(初期の版)と時効ポリシーの法定値をシードする
 * (docs/changesets/20260906-paid-leave-schedule-assessment/spec.md 論点4・論点16、
 * 労働基準法第39条第1項・第2項・第3項、労働基準法施行規則第24条の3・別表第1)。
 *
 * 通常・比例の表は`PublishPaidLeaveGrantPolicyVersion`・`PublishProportionalGrantPolicyVersion`のCommandで
 * 初期の版(v1)を公開する(イベントを記録し、Projectorが表を作る。変更セット 20261128-grant-rules-events 論点3)。
 * 版が既に1つでもあれば何もしない(再実行で版を増やさない)。時効の表は対象外のため直接書く。
 *
 * 値は本変更セット実装時点で一般的に参照される法定基準表に基づく。運用開始前に
 * 社労士確認を行うこと(CLAUDE.md原則8「最終設定は社労士確認が前提」)。
 */
class PaidLeaveGrantPolicySeeder extends Seeder
{
    public const VERSION = 'v1';

    public function run(): void
    {
        $this->publishNormalGrantPolicy();
        $this->publishProportionalGrantPolicy();
        $this->seedExpiryPolicy();
    }

    /**
     * 通常付与(労働基準法第39条第1項・第2項)。継続勤務月数→付与日数。
     */
    private function publishNormalGrantPolicy(): void
    {
        if (PaidLeaveGrantPolicy::query()->exists()) {
            return;
        }

        $rows = [
            6 => 10,
            18 => 11,
            30 => 12,
            42 => 14,
            54 => 16,
            66 => 18,
            78 => 20,
        ];

        $rows = array_map(
            fn (int $months, int $days) => ['continuous_service_months' => $months, 'grant_days' => (float) $days],
            array_keys($rows),
            array_values($rows),
        );

        app(CommandBus::class)->dispatch(new PublishPaidLeaveGrantPolicyVersion(rows: $rows));
    }

    /**
     * 比例付与(労働基準法第39条第3項、労働基準法施行規則第24条の3・別表第1)。
     * 週所定労働日数区分×継続勤務月数→付与日数。
     */
    private function publishProportionalGrantPolicy(): void
    {
        if (PaidLeaveProportionalGrantPolicy::query()->exists()) {
            return;
        }

        $table = [
            // 週4日(年間所定労働日数169日〜216日)
            '4' => [6 => 7, 18 => 8, 30 => 9, 42 => 10, 54 => 12, 66 => 13, 78 => 15],
            // 週3日(年間所定労働日数121日〜168日)
            '3' => [6 => 5, 18 => 6, 30 => 6, 42 => 8, 54 => 9, 66 => 10, 78 => 11],
            // 週2日(年間所定労働日数73日〜120日)
            '2' => [6 => 3, 18 => 4, 30 => 4, 42 => 5, 54 => 6, 66 => 6, 78 => 7],
            // 週1日(年間所定労働日数48日〜72日)
            '1' => [6 => 1, 18 => 2, 30 => 2, 42 => 2, 54 => 3, 66 => 3, 78 => 3],
        ];

        $rows = [];
        foreach ($table as $category => $monthsToDays) {
            foreach ($monthsToDays as $months => $days) {
                $rows[] = [
                    'weekly_scheduled_days_category' => (string) $category,
                    'continuous_service_months' => $months,
                    'grant_days' => (float) $days,
                ];
            }
        }

        app(CommandBus::class)->dispatch(new PublishProportionalGrantPolicyVersion(rows: $rows));
    }

    /**
     * 時効(労働基準法第115条、既定2年)。
     */
    private function seedExpiryPolicy(): void
    {
        PaidLeaveGrantExpiryPolicy::query()->updateOrCreate(
            ['version' => self::VERSION],
            ['expiry_years' => 2, 'is_active' => true],
        );
    }
}
