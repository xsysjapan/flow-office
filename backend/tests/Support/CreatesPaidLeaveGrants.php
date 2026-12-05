<?php

namespace Tests\Support;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\PaidLeaveSchedule\Commands\CreatePaidLeaveGrantRule;
use App\Domain\PaidLeaveSchedule\Commands\DeletePaidLeaveGrantRule;
use App\Domain\PaidLeaveSchedule\Commands\PublishPaidLeaveGrantPolicyVersion;
use App\Domain\PaidLeaveSchedule\Commands\PublishProportionalGrantPolicyVersion;
use App\Domain\PaidLeaveSchedule\Commands\UpdatePaidLeaveGrantRule;
use App\Models\PaidLeaveGrantRule;
use App\Models\PaidLeaveGrantRuleStep;

/**
 * 有給の付与ルール・法定の付与表を、Command(イベント → Projector)で作るテスト用の補助(TestCaseで使う)。
 * テストのために表を直接書かない(変更セット 20261128-grant-rules-events 論点3)。
 *
 * 属性はAPIと同じ名前(snake_case)。省略した項目は Handler の既定値(80・6・12・年度はじめ一斉付与・有効)になる。
 */
trait CreatesPaidLeaveGrants
{
    /**
     * @param  array<string, mixed>  $attributes  name・work_style_id・min_attendance_rate・first_grant_after_months・grant_cycle_months・grant_cycle_type・is_active
     * @param  list<array<string, mixed>>  $steps  grant_category(省略時normal)・continuous_service_months・grant_days
     * @return string 作成したルールのID
     */
    protected function createPaidLeaveGrantRule(array $attributes = [], array $steps = []): string
    {
        return app(CommandBus::class)->dispatch(new CreatePaidLeaveGrantRule(
            name: $attributes['name'] ?? '有給付与ルール',
            workStyleId: $attributes['work_style_id'] ?? null,
            minAttendanceRate: $attributes['min_attendance_rate'] ?? null,
            firstGrantAfterMonths: $attributes['first_grant_after_months'] ?? null,
            grantCycleMonths: $attributes['grant_cycle_months'] ?? null,
            grantCycleType: $attributes['grant_cycle_type'] ?? null,
            isActive: $attributes['is_active'] ?? null,
            steps: $steps,
        ));
    }

    /**
     * ルールを作ってモデルを返す(テストで行の内容を読むため)。
     *
     * @param  array<string, mixed>  $attributes
     * @param  list<array<string, mixed>>  $steps
     */
    protected function createPaidLeaveGrantRuleModel(array $attributes = [], array $steps = []): PaidLeaveGrantRule
    {
        return PaidLeaveGrantRule::query()->findOrFail($this->createPaidLeaveGrantRule($attributes, $steps));
    }

    /**
     * 段を1件足す。段は親のイベントが全件を持つため、既存の段を読んで全置換する。
     *
     * @param  array<string, mixed>  $step
     */
    protected function addPaidLeaveGrantRuleStep(PaidLeaveGrantRule $rule, array $step): void
    {
        $steps = $rule->steps()->get(['grant_category', 'continuous_service_months', 'grant_days'])
            ->map(fn (PaidLeaveGrantRuleStep $existing) => $existing->only(['grant_category', 'continuous_service_months', 'grant_days']))
            ->all();

        $this->updatePaidLeaveGrantRule($rule->id, [], [...$steps, $step + ['grant_category' => 'normal']]);
    }

    /**
     * 段の内容を書き換える(段は親のイベントが全件を持つため、全段を読んで変換し、全置換する)。
     *
     * @param  callable(array<string, mixed>): array<string, mixed>  $change
     */
    protected function changePaidLeaveGrantRuleSteps(PaidLeaveGrantRule $rule, callable $change): void
    {
        $steps = $rule->steps()->get(['grant_category', 'continuous_service_months', 'grant_days'])
            ->map(fn (PaidLeaveGrantRuleStep $step) => $change($step->only(['grant_category', 'continuous_service_months', 'grant_days'])))
            ->all();

        $this->updatePaidLeaveGrantRule($rule->id, [], $steps);
    }

    /**
     * @param  array<string, mixed>  $attributes  name・work_style_id(キーがあれば変える)・min_attendance_rate・first_grant_after_months・grant_cycle_months・grant_cycle_type・is_active
     * @param  list<array<string, mixed>>|null  $steps  null なら現在の段を保つ
     */
    protected function updatePaidLeaveGrantRule(string $ruleId, array $attributes = [], ?array $steps = null): void
    {
        $steps ??= PaidLeaveGrantRuleStep::query()
            ->where('rule_id', $ruleId)
            ->orderBy('continuous_service_months')
            ->get(['grant_category', 'continuous_service_months', 'grant_days'])
            ->map(fn (PaidLeaveGrantRuleStep $step) => $step->getAttributes())
            ->all();

        app(CommandBus::class)->dispatch(new UpdatePaidLeaveGrantRule(
            ruleId: $ruleId,
            name: $attributes['name'] ?? \App\Models\PaidLeaveGrantRule::query()->findOrFail($ruleId)->name,
            workStyleIdGiven: array_key_exists('work_style_id', $attributes),
            workStyleId: $attributes['work_style_id'] ?? null,
            minAttendanceRate: $attributes['min_attendance_rate'] ?? null,
            firstGrantAfterMonths: $attributes['first_grant_after_months'] ?? null,
            grantCycleMonths: $attributes['grant_cycle_months'] ?? null,
            grantCycleType: $attributes['grant_cycle_type'] ?? null,
            isActive: $attributes['is_active'] ?? null,
            steps: array_values($steps),
        ));
    }

    /**
     * 初期の法定の表と初期の全社の有給付与ルール(年度はじめ一斉付与)を、開発・新規導入と同じシーダーで作る。
     * 以前はマイグレーションが作っていたため、そのテストの前提として明示する。
     */
    protected function seedDefaultPaidLeaveGrantRule(): void
    {
        (new \Database\Seeders\PaidLeaveGrantPolicySeeder)->run();
        (new \Database\Seeders\PaidLeaveGrantRuleSeeder)->run();
    }

    /**
     * 有効な付与ルールを全て無効にする(Commandで1件ずつ)。
     */
    protected function deactivatePaidLeaveGrantRules(): void
    {
        foreach (PaidLeaveGrantRule::query()->where('is_active', true)->pluck('id') as $ruleId) {
            $this->updatePaidLeaveGrantRule((string) $ruleId, ['is_active' => false]);
        }
    }

    protected function deletePaidLeaveGrantRule(string $ruleId): void
    {
        app(CommandBus::class)->dispatch(new DeletePaidLeaveGrantRule(ruleId: $ruleId));
    }

    /**
     * @param  list<array{continuous_service_months: int, grant_days: float|int}>  $rows
     * @return string 公開した版
     */
    protected function publishPaidLeaveGrantPolicy(array $rows): string
    {
        return app(CommandBus::class)->dispatch(new PublishPaidLeaveGrantPolicyVersion(rows: array_map(
            fn (array $row) => ['continuous_service_months' => (int) $row['continuous_service_months'], 'grant_days' => (float) $row['grant_days']],
            $rows,
        )));
    }

    /**
     * @param  list<array{weekly_scheduled_days_category: string, continuous_service_months: int, grant_days: float|int}>  $rows
     * @return string 公開した版
     */
    protected function publishPaidLeaveProportionalGrantPolicy(array $rows): string
    {
        return app(CommandBus::class)->dispatch(new PublishProportionalGrantPolicyVersion(rows: array_map(
            fn (array $row) => [
                'weekly_scheduled_days_category' => (string) $row['weekly_scheduled_days_category'],
                'continuous_service_months' => (int) $row['continuous_service_months'],
                'grant_days' => (float) $row['grant_days'],
            ],
            $rows,
        )));
    }
}
