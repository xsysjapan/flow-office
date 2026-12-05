<?php

namespace Tests\Feature\PaidLeaveSchedule;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\PaidLeaveSchedule\Commands\DeletePaidLeaveGrantRule;
use App\Domain\PaidLeaveSchedule\Commands\PublishPaidLeaveGrantPolicyVersion;
use App\Jobs\ReapplyPaidLeaveSchedulePolicyJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Tests\Support\CreatesPaidLeaveGrants;
use Tests\TestCase;

/**
 * 有給の付与ルール・法定の付与表のイベントに、Reactor(`ReapplyPaidLeaveSchedulePolicyOnGrantChangedReactor`)が反応して
 * 付与予定の作り直しのJobを積むこと(変更セット 20261128-grant-rules-events 論点2)。
 * Jobは afterCommit で積むため、Queue::fake で「積んだこと」を確かめる。
 */
class PaidLeaveGrantRuleReactorTest extends TestCase
{
    use CreatesPaidLeaveGrants;
    use RefreshDatabase;

    public function test_creating_a_rule_queues_the_reapply_job_once(): void
    {
        Queue::fake();

        $this->createPaidLeaveGrantRule(['name' => '全社']);

        Queue::assertPushed(ReapplyPaidLeaveSchedulePolicyJob::class, 1);
    }

    public function test_updating_a_rule_queues_the_reapply_job(): void
    {
        $ruleId = $this->createPaidLeaveGrantRule(['name' => '全社']);
        Queue::fake();

        $this->updatePaidLeaveGrantRule($ruleId, ['name' => '改名']);

        Queue::assertPushed(ReapplyPaidLeaveSchedulePolicyJob::class, 1);
    }

    public function test_deleting_an_inactive_rule_queues_the_reapply_job(): void
    {
        $ruleId = $this->createPaidLeaveGrantRule(['is_active' => false]);
        Queue::fake();

        $this->deletePaidLeaveGrantRule($ruleId);

        Queue::assertPushed(ReapplyPaidLeaveSchedulePolicyJob::class, 1);
    }

    public function test_publishing_the_normal_and_the_proportional_policy_each_queue_the_job(): void
    {
        Queue::fake();

        $this->publishPaidLeaveGrantPolicy([['continuous_service_months' => 6, 'grant_days' => 10]]);
        $this->publishPaidLeaveProportionalGrantPolicy([['weekly_scheduled_days_category' => '4', 'continuous_service_months' => 6, 'grant_days' => 7]]);

        Queue::assertPushed(ReapplyPaidLeaveSchedulePolicyJob::class, 2);
    }

    public function test_a_rejected_change_queues_nothing(): void
    {
        Queue::fake();

        try {
            $this->publishPaidLeaveGrantPolicy([
                ['continuous_service_months' => 6, 'grant_days' => 10],
                ['continuous_service_months' => 6, 'grant_days' => 11],
            ]);
            $this->fail('重複が拒否されなかった。');
        } catch (ValidationException) {
            // 期待どおり
        }

        Queue::assertNothingPushed();
    }

    public function test_a_rule_that_is_still_active_cannot_be_deleted_and_queues_nothing(): void
    {
        $ruleId = $this->createPaidLeaveGrantRule();
        Queue::fake();

        try {
            app(CommandBus::class)->dispatch(new DeletePaidLeaveGrantRule(ruleId: $ruleId));
            $this->fail('有効なルールが削除できてしまった。');
        } catch (\App\Domain\EventSourcing\Exceptions\DomainRuleException) {
            // 期待どおり
        }

        Queue::assertNothingPushed();
    }

    public function test_publish_command_is_the_entry_for_the_policy_version(): void
    {
        Queue::fake();

        $version = app(CommandBus::class)->dispatch(new PublishPaidLeaveGrantPolicyVersion(rows: [
            ['continuous_service_months' => 6, 'grant_days' => 10],
        ]));

        $this->assertSame('v1', $version);
        Queue::assertPushed(ReapplyPaidLeaveSchedulePolicyJob::class, 1);
    }
}
