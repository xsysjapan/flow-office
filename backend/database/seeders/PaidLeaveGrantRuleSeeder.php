<?php

namespace Database\Seeders;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\PaidLeaveSchedule\Commands\CreatePaidLeaveGrantRule;
use App\Models\PaidLeaveGrantPolicy;
use App\Models\PaidLeaveGrantRule;
use App\Models\PaidLeaveGrantRuleStep;
use App\Models\PaidLeaveProportionalGrantPolicy;
use Illuminate\Database\Seeder;

/**
 * 初期の全社の有給付与ルール(年度はじめ一斉付与)を、CreatePaidLeaveGrantRuleのCommandで作る
 * (変更セット 20261128-grant-rules-events 論点3)。開発・テストのシーダーとオンボーディングから呼ぶ。
 *
 * 段は、現在有効な法定の通常表と比例表(`PaidLeaveGrantPolicySeeder`が公開した版)の写し(通常・週4〜1日)。
 * 有効な全社のルールが既にあれば何もしない(再実行に耐える)。法定の表が無ければ段は空のまま作る。
 */
class PaidLeaveGrantRuleSeeder extends Seeder
{
    public const NAME = '全社共通(年度はじめ一斉付与)';

    public function run(): void
    {
        $exists = PaidLeaveGrantRule::query()
            ->whereNull('work_style_id')
            ->where('is_active', true)
            ->exists();

        if ($exists) {
            return;
        }

        app(CommandBus::class)->dispatch(new CreatePaidLeaveGrantRule(
            name: self::NAME,
            workStyleId: null,
            minAttendanceRate: 80,
            firstGrantAfterMonths: 6,
            grantCycleMonths: 12,
            grantCycleType: PaidLeaveGrantRule::CYCLE_TYPE_MASS_GRANT_MONTH,
            isActive: true,
            steps: $this->statutorySteps(),
        ));
    }

    /**
     * @return list<array{grant_category: string, continuous_service_months: int, grant_days: int}>
     */
    private function statutorySteps(): array
    {
        $steps = [];

        $normalVersion = PaidLeaveGrantPolicy::latestVersion();
        if ($normalVersion !== null) {
            $rows = PaidLeaveGrantPolicy::query()
                ->where('version', $normalVersion)
                ->where('is_active', true)
                ->orderBy('continuous_service_months')
                ->get(['continuous_service_months', 'grant_days']);

            foreach ($rows as $row) {
                $steps[] = [
                    'grant_category' => PaidLeaveGrantRuleStep::CATEGORY_NORMAL,
                    'continuous_service_months' => (int) $row->continuous_service_months,
                    'grant_days' => (int) $row->grant_days,
                ];
            }
        }

        $proportionalVersion = PaidLeaveProportionalGrantPolicy::latestVersion();
        if ($proportionalVersion !== null) {
            $rows = PaidLeaveProportionalGrantPolicy::query()
                ->where('version', $proportionalVersion)
                ->where('is_active', true)
                ->orderBy('weekly_scheduled_days_category')
                ->orderBy('continuous_service_months')
                ->get(['weekly_scheduled_days_category', 'continuous_service_months', 'grant_days']);

            foreach ($rows as $row) {
                $steps[] = [
                    'grant_category' => 'proportional_'.$row->weekly_scheduled_days_category,
                    'continuous_service_months' => (int) $row->continuous_service_months,
                    'grant_days' => (int) $row->grant_days,
                ];
            }
        }

        return $steps;
    }
}
