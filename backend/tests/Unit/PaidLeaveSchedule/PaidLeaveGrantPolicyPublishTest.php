<?php

namespace Tests\Unit\PaidLeaveSchedule;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\PaidLeaveSchedule\Commands\PublishPaidLeaveGrantPolicyVersion;
use App\Models\PaidLeaveGrantPolicy;
use App\Models\PaidLeaveProportionalGrantPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Spatie\EventSourcing\StoredEvents\Models\EloquentStoredEvent;
use Tests\Support\CreatesPaidLeaveGrants;
use Tests\TestCase;

/**
 * 法定の付与表(通常・比例)の版の公開(変更セット 20261128-grant-rules-events 論点2)。
 * 版は追記のみ・番号は集約が採番する。行はProjectorが書く。
 */
class PaidLeaveGrantPolicyPublishTest extends TestCase
{
    use CreatesPaidLeaveGrants;
    use RefreshDatabase;

    private function eventCount(string $eventClass): int
    {
        return EloquentStoredEvent::query()->where('event_class', $eventClass)->count();
    }

    public function test_the_first_publish_is_v1_and_its_rows_are_projected_with_the_effective_date(): void
    {
        Carbon::setTestNow('2026-11-29 08:00:00');

        $version = $this->publishPaidLeaveGrantPolicy([
            ['continuous_service_months' => 6, 'grant_days' => 10],
            ['continuous_service_months' => 18, 'grant_days' => 11],
        ]);

        $this->assertSame('v1', $version);
        $this->assertSame(1, $this->eventCount('paid_leave_grant_policy.version_published'));

        $rows = PaidLeaveGrantPolicy::query()->where('version', 'v1')->orderBy('continuous_service_months')->get();
        $this->assertSame([6, 18], $rows->pluck('continuous_service_months')->map(fn ($m) => (int) $m)->all());
        $this->assertSame([10.0, 11.0], $rows->pluck('grant_days')->map(fn ($d) => (float) $d)->all());
        $this->assertSame('2026-11-29', $rows->first()->effective_from->format('Y-m-d'));
        $this->assertTrue($rows->first()->is_active);

        Carbon::setTestNow();
    }

    public function test_later_publishes_get_the_next_version_and_the_earlier_versions_are_kept(): void
    {
        $this->publishPaidLeaveGrantPolicy([['continuous_service_months' => 6, 'grant_days' => 10]]);
        $version = $this->publishPaidLeaveGrantPolicy([['continuous_service_months' => 6, 'grant_days' => 12]]);

        $this->assertSame('v2', $version);
        $this->assertSame(2, PaidLeaveGrantPolicy::query()->count());
        $this->assertSame(10.0, (float) PaidLeaveGrantPolicy::query()->where('version', 'v1')->value('grant_days'));
        $this->assertSame('v2', PaidLeaveGrantPolicy::latestVersion());
    }

    public function test_duplicate_months_in_the_normal_table_are_rejected_and_nothing_is_recorded(): void
    {
        try {
            $this->publishPaidLeaveGrantPolicy([
                ['continuous_service_months' => 6, 'grant_days' => 10],
                ['continuous_service_months' => 6, 'grant_days' => 11],
            ]);
            $this->fail('重複が拒否されなかった。');
        } catch (ValidationException $e) {
            $this->assertSame(['continuous_service_monthsは重複できません。'], $e->errors()['rows'] ?? null);
        }

        $this->assertSame(0, $this->eventCount('paid_leave_grant_policy.version_published'));
        $this->assertSame(0, PaidLeaveGrantPolicy::query()->count());
    }

    public function test_publish_command_takes_the_rows_as_given(): void
    {
        $version = app(CommandBus::class)->dispatch(new PublishPaidLeaveGrantPolicyVersion(rows: [
            ['continuous_service_months' => 6, 'grant_days' => 10.5],
        ]));

        $this->assertSame('v1', $version);
        $this->assertSame(10.5, (float) PaidLeaveGrantPolicy::query()->value('grant_days'));
    }

    public function test_the_proportional_table_is_published_per_category_and_versioned_separately(): void
    {
        $this->publishPaidLeaveGrantPolicy([['continuous_service_months' => 6, 'grant_days' => 10]]);

        $first = $this->publishPaidLeaveProportionalGrantPolicy([
            ['weekly_scheduled_days_category' => '4', 'continuous_service_months' => 6, 'grant_days' => 7],
            ['weekly_scheduled_days_category' => '1', 'continuous_service_months' => 6, 'grant_days' => 1],
        ]);
        $second = $this->publishPaidLeaveProportionalGrantPolicy([
            ['weekly_scheduled_days_category' => '4', 'continuous_service_months' => 6, 'grant_days' => 8],
        ]);

        $this->assertSame('v1', $first);
        $this->assertSame('v2', $second);
        $this->assertSame(2, $this->eventCount('paid_leave_proportional_grant_policy.version_published'));
        $this->assertSame(['4', '1'], PaidLeaveProportionalGrantPolicy::query()->where('version', 'v1')->orderBy('id')->pluck('weekly_scheduled_days_category')->all());
        $this->assertSame('v2', PaidLeaveProportionalGrantPolicy::latestVersion());
        $this->assertSame(1, PaidLeaveGrantPolicy::query()->count());
    }

    public function test_duplicate_category_and_months_in_the_proportional_table_are_rejected(): void
    {
        try {
            $this->publishPaidLeaveProportionalGrantPolicy([
                ['weekly_scheduled_days_category' => '4', 'continuous_service_months' => 6, 'grant_days' => 7],
                ['weekly_scheduled_days_category' => '4', 'continuous_service_months' => 6, 'grant_days' => 8],
            ]);
            $this->fail('重複が拒否されなかった。');
        } catch (ValidationException $e) {
            $this->assertSame(['weekly_scheduled_days_categoryとcontinuous_service_monthsの組み合わせは重複できません。'], $e->errors()['rows'] ?? null);
        }

        $this->assertSame(0, PaidLeaveProportionalGrantPolicy::query()->count());
    }
}
