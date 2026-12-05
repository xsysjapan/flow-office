<?php

namespace Tests\Unit\PaidLeaveSchedule;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\EventSourcing\Exceptions\DomainRuleException;
use App\Domain\PaidLeaveSchedule\Commands\UpdatePaidLeaveGrantRule;
use App\Models\PaidLeaveGrantRule;
use App\Models\PaidLeaveGrantRuleStep;
use App\Models\WorkStyle;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Spatie\EventSourcing\StoredEvents\Models\EloquentStoredEvent;
use Tests\Support\CreatesPaidLeaveGrants;
use Tests\TestCase;

/**
 * 有給の付与ルールの業務ルール(変更セット 20261128-grant-rules-events 論点2)。
 * Command → Handler → 集約 → イベント → Projectorの結果を、DB(SQLite+Eloquent)で直接確かめる。
 */
class PaidLeaveGrantRuleCommandTest extends TestCase
{
    use CreatesPaidLeaveGrants;
    use RefreshDatabase;

    private function createWorkStyle(string $code = 'NORMAL'): WorkStyle
    {
        return WorkStyle::query()->create([
            'code' => $code,
            'name' => $code,
            'work_time_system' => WorkStyle::WORK_TIME_SYSTEM_FIXED,
            'workday_boundary_type' => WorkStyle::WORKDAY_BOUNDARY_MIDNIGHT,
            'prescribed_daily_minutes' => 480,
            'prescribed_weekly_minutes' => 2400,
            'weekly_scheduled_days' => 5,
            'legal_holiday_rule' => WorkStyle::LEGAL_HOLIDAY_RULE_WEEKLY,
        ]);
    }

    private function assertRejectedWith(callable $callback, string $key, string $message): void
    {
        try {
            $callback();
        } catch (ValidationException $e) {
            $this->assertSame([$message], $e->errors()[$key] ?? null, 'errors: '.json_encode($e->errors(), JSON_UNESCAPED_UNICODE));

            return;
        }

        $this->fail('ValidationException が発生しなかった。');
    }

    private function eventCount(string $eventClass): int
    {
        return EloquentStoredEvent::query()->where('event_class', $eventClass)->count();
    }

    public function test_create_records_the_event_and_projects_the_rule_with_the_default_values(): void
    {
        $ruleId = $this->createPaidLeaveGrantRule(['name' => '全社'], [
            ['continuous_service_months' => 6, 'grant_days' => 10],
            ['grant_category' => 'proportional_4', 'continuous_service_months' => 6, 'grant_days' => 7],
        ]);

        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $ruleId);
        $this->assertSame(1, $this->eventCount('paid_leave_grant_rule.created'));

        $rule = PaidLeaveGrantRule::query()->findOrFail($ruleId);
        $this->assertSame('全社', $rule->name);
        $this->assertNull($rule->work_style_id);
        $this->assertSame(80, $rule->min_attendance_rate);
        $this->assertSame(6, $rule->first_grant_after_months);
        $this->assertSame(12, $rule->grant_cycle_months);
        $this->assertSame(PaidLeaveGrantRule::CYCLE_TYPE_MASS_GRANT_MONTH, $rule->grant_cycle_type);
        $this->assertTrue($rule->is_active);

        $steps = PaidLeaveGrantRuleStep::query()->where('rule_id', $ruleId)->orderBy('grant_category')->get();
        $this->assertSame(['normal', 'proportional_4'], $steps->pluck('grant_category')->all());
        $this->assertSame([10, 7], $steps->map(fn ($step) => (int) $step->grant_days)->all());
    }

    public function test_the_rule_created_at_is_the_time_of_the_event_and_is_kept_by_later_updates(): void
    {
        Carbon::setTestNow('2026-11-01 09:00:00');
        $ruleId = $this->createPaidLeaveGrantRule();

        $this->assertSame('2026-11-01 09:00:00', PaidLeaveGrantRule::query()->findOrFail($ruleId)->created_at->format('Y-m-d H:i:s'));

        Carbon::setTestNow('2026-11-05 10:00:00');
        $this->updatePaidLeaveGrantRule($ruleId, ['name' => '改名']);

        $rule = PaidLeaveGrantRule::query()->findOrFail($ruleId);
        $this->assertSame('2026-11-01 09:00:00', $rule->created_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-05 10:00:00', $rule->updated_at->format('Y-m-d H:i:s'));

        Carbon::setTestNow();
    }

    public function test_steps_below_the_statutory_minimum_are_rejected_and_equal_values_are_accepted(): void
    {
        $this->publishPaidLeaveGrantPolicy([
            ['continuous_service_months' => 6, 'grant_days' => 10],
        ]);

        $this->assertRejectedWith(
            fn () => $this->createPaidLeaveGrantRule([], [['continuous_service_months' => 6, 'grant_days' => 9]]),
            'steps.0.grant_days',
            '通常の継続勤務6か月時点の法定最低付与日数(10日)を下回っています。',
        );
        $this->assertSame(0, $this->eventCount('paid_leave_grant_rule.created'));

        $this->createPaidLeaveGrantRule([], [['continuous_service_months' => 6, 'grant_days' => 10]]);
        $this->assertSame(1, $this->eventCount('paid_leave_grant_rule.created'));
    }

    public function test_a_step_without_a_statutory_row_is_not_checked(): void
    {
        $this->publishPaidLeaveGrantPolicy([
            ['continuous_service_months' => 6, 'grant_days' => 10],
        ]);

        $this->createPaidLeaveGrantRule([], [['continuous_service_months' => 3, 'grant_days' => 0]]);

        $this->assertSame(1, $this->eventCount('paid_leave_grant_rule.created'));
    }

    public function test_the_proportional_steps_are_checked_against_the_proportional_table(): void
    {
        $this->publishPaidLeaveProportionalGrantPolicy([
            ['weekly_scheduled_days_category' => '4', 'continuous_service_months' => 6, 'grant_days' => 7],
        ]);

        $this->assertRejectedWith(
            fn () => $this->createPaidLeaveGrantRule([], [['grant_category' => 'proportional_4', 'continuous_service_months' => 6, 'grant_days' => 6]]),
            'steps.0.grant_days',
            '週4日の継続勤務6か月時点の法定最低付与日数(7日)を下回っています。',
        );
    }

    public function test_the_same_grant_category_cannot_repeat_the_same_months(): void
    {
        $this->assertRejectedWith(
            fn () => $this->createPaidLeaveGrantRule([], [
                ['continuous_service_months' => 6, 'grant_days' => 10],
                ['continuous_service_months' => 6, 'grant_days' => 11],
            ]),
            'steps.1.continuous_service_months',
            '同じ区分の付与日数の表に、継続勤務月数が重複しています。',
        );

        // 区分が違えば同じ月数でよい。
        $this->createPaidLeaveGrantRule([], [
            ['continuous_service_months' => 6, 'grant_days' => 10],
            ['grant_category' => 'proportional_4', 'continuous_service_months' => 6, 'grant_days' => 7],
        ]);
        $this->assertSame(1, $this->eventCount('paid_leave_grant_rule.created'));
    }

    public function test_an_active_rule_for_the_same_work_style_cannot_be_duplicated(): void
    {
        $workStyle = $this->createWorkStyle();
        $this->createPaidLeaveGrantRule(['work_style_id' => $workStyle->id]);

        $this->assertRejectedWith(
            fn () => $this->createPaidLeaveGrantRule(['work_style_id' => $workStyle->id]),
            'work_style_id',
            '同じ勤務形態の有効な付与ルールが既にあります。',
        );

        // 無効なルールなら同じ勤務形態でも作れる。
        $this->createPaidLeaveGrantRule(['work_style_id' => $workStyle->id, 'is_active' => false]);
        $this->assertSame(2, PaidLeaveGrantRule::query()->count());
    }

    public function test_global_rules_are_not_limited_by_the_work_style_uniqueness(): void
    {
        $this->createPaidLeaveGrantRule(['name' => '全社A']);
        $this->createPaidLeaveGrantRule(['name' => '全社B']);

        $this->assertSame(2, PaidLeaveGrantRule::query()->whereNull('work_style_id')->count());
    }

    public function test_activating_a_rule_checks_the_work_style_uniqueness(): void
    {
        $workStyle = $this->createWorkStyle();
        $this->createPaidLeaveGrantRule(['work_style_id' => $workStyle->id]);
        $inactive = $this->createPaidLeaveGrantRule(['work_style_id' => $workStyle->id, 'is_active' => false]);

        $this->assertRejectedWith(
            fn () => $this->updatePaidLeaveGrantRule($inactive, ['is_active' => true]),
            'work_style_id',
            '同じ勤務形態の有効な付与ルールが既にあります。',
        );
        $this->assertFalse(PaidLeaveGrantRule::query()->findOrFail($inactive)->is_active);
    }

    public function test_update_keeps_the_values_that_were_not_sent(): void
    {
        $workStyle = $this->createWorkStyle();
        $ruleId = $this->createPaidLeaveGrantRule([
            'name' => '元の名前',
            'work_style_id' => $workStyle->id,
            'min_attendance_rate' => 75,
            'first_grant_after_months' => 0,
            'grant_cycle_months' => 24,
        ], [['continuous_service_months' => 6, 'grant_days' => 10]]);

        $this->updatePaidLeaveGrantRule($ruleId, ['name' => '新しい名前']);

        $rule = PaidLeaveGrantRule::query()->findOrFail($ruleId);
        $this->assertSame('新しい名前', $rule->name);
        $this->assertSame($workStyle->id, $rule->work_style_id);
        $this->assertSame(75, $rule->min_attendance_rate);
        $this->assertSame(0, $rule->first_grant_after_months);
        $this->assertSame(24, $rule->grant_cycle_months);
        $this->assertSame(1, $this->eventCount('paid_leave_grant_rule.updated'));
    }

    public function test_update_can_clear_the_work_style_when_it_is_sent_as_null(): void
    {
        $workStyle = $this->createWorkStyle();
        $ruleId = $this->createPaidLeaveGrantRule(['work_style_id' => $workStyle->id]);

        $this->updatePaidLeaveGrantRule($ruleId, ['work_style_id' => null]);

        $this->assertNull(PaidLeaveGrantRule::query()->findOrFail($ruleId)->work_style_id);
    }

    public function test_update_replaces_the_steps_and_the_event_has_the_whole_state(): void
    {
        $ruleId = $this->createPaidLeaveGrantRule([], [['continuous_service_months' => 6, 'grant_days' => 10]]);

        $this->updatePaidLeaveGrantRule($ruleId, [], [
            ['continuous_service_months' => 18, 'grant_days' => 11],
            ['continuous_service_months' => 30, 'grant_days' => 12],
        ]);

        $this->assertSame([18, 30], PaidLeaveGrantRuleStep::query()->where('rule_id', $ruleId)->orderBy('continuous_service_months')->pluck('continuous_service_months')->map(fn ($m) => (int) $m)->all());

        $event = EloquentStoredEvent::query()->where('event_class', 'paid_leave_grant_rule.updated')->firstOrFail();
        $properties = $event->event_properties;
        $this->assertSame($ruleId, $properties['ruleId']);
        $this->assertSame('有給付与ルール', $properties['name']);
        $this->assertSame(80, $properties['minAttendanceRate']);
        $this->assertSame(6, $properties['firstGrantAfterMonths']);
        $this->assertSame(12, $properties['grantCycleMonths']);
        $this->assertSame('mass_grant_month', $properties['grantCycleType']);
        $this->assertTrue($properties['isActive']);
        $this->assertCount(2, $properties['steps']);
        $this->assertSame(['grant_category', 'continuous_service_months', 'grant_days'], array_keys($properties['steps'][0]));
    }

    public function test_updating_a_missing_rule_is_not_found(): void
    {
        $this->expectException(ModelNotFoundException::class);

        app(CommandBus::class)->dispatch(new UpdatePaidLeaveGrantRule(
            ruleId: '00000000-0000-4000-8000-000000000000',
            name: '存在しない',
            workStyleIdGiven: false,
            workStyleId: null,
            minAttendanceRate: null,
            firstGrantAfterMonths: null,
            grantCycleMonths: null,
            grantCycleType: null,
            isActive: null,
            steps: [],
        ));
    }

    public function test_an_active_rule_cannot_be_deleted(): void
    {
        $ruleId = $this->createPaidLeaveGrantRule([], [['continuous_service_months' => 6, 'grant_days' => 10]]);

        try {
            $this->deletePaidLeaveGrantRule($ruleId);
            $this->fail('有効なルールが削除できてしまった。');
        } catch (DomainRuleException $e) {
            $this->assertSame('有効な付与ルールは削除できません。先に無効化してください。', $e->getMessage());
        }

        $this->assertTrue(PaidLeaveGrantRule::query()->whereKey($ruleId)->exists());
        $this->assertSame(0, $this->eventCount('paid_leave_grant_rule.deleted'));
    }

    public function test_an_inactive_rule_is_deleted_with_its_steps(): void
    {
        $ruleId = $this->createPaidLeaveGrantRule(['is_active' => false], [['continuous_service_months' => 6, 'grant_days' => 10]]);

        $this->deletePaidLeaveGrantRule($ruleId);

        $this->assertFalse(PaidLeaveGrantRule::query()->whereKey($ruleId)->exists());
        $this->assertSame(0, PaidLeaveGrantRuleStep::query()->where('rule_id', $ruleId)->count());
        $this->assertSame(1, $this->eventCount('paid_leave_grant_rule.deleted'));
    }

    public function test_a_deleted_rule_cannot_be_updated_again(): void
    {
        $ruleId = $this->createPaidLeaveGrantRule(['is_active' => false]);
        $this->deletePaidLeaveGrantRule($ruleId);

        $this->expectException(ModelNotFoundException::class);
        $this->updatePaidLeaveGrantRule($ruleId, ['name' => '削除後']);
    }
}
