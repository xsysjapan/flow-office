<?php

namespace Tests\Unit\Leave;

use App\Domain\CompensatoryLeave\Aggregates\CompensatoryLeaveRequestAggregate;
use App\Domain\CompensatoryLeave\Events\CompensatoryLeaveRequestApproved;
use App\Domain\CompensatoryLeave\Events\CompensatoryLeaveRequestCancelled;
use App\Domain\CompensatoryLeave\Events\CompensatoryLeaveRequestCancellationEnded;
use App\Domain\CompensatoryLeave\Events\CompensatoryLeaveRequestCancellationRequested;
use App\Domain\CompensatoryLeave\Events\CompensatoryLeaveRequested;
use App\Domain\EventSourcing\Exceptions\DomainRuleException;
use App\Domain\Leave\Support\LeaveCancellationRequestStatus;
use App\Domain\PaidLeaveRequest\Aggregates\PaidLeaveRequestAggregate;
use App\Domain\PaidLeaveRequest\Events\PaidLeaveRequestLifecycleApproved;
use App\Domain\PaidLeaveRequest\Events\PaidLeaveRequestLifecycleCancelled;
use App\Domain\PaidLeaveRequest\Events\PaidLeaveRequestLifecycleCancellationEnded;
use App\Domain\PaidLeaveRequest\Events\PaidLeaveRequestLifecycleCancellationRequested;
use App\Domain\PaidLeaveRequest\Events\PaidLeaveRequestLifecycleRequested;
use App\Domain\SpecialLeave\Aggregates\SpecialLeaveRequestAggregate;
use App\Domain\SpecialLeave\Events\SpecialLeaveRequestApproved;
use App\Domain\SpecialLeave\Events\SpecialLeaveRequestCancelled;
use App\Domain\SpecialLeave\Events\SpecialLeaveRequestCancellationEnded;
use App\Domain\SpecialLeave\Events\SpecialLeaveRequestCancellationRequested;
use App\Domain\SpecialLeave\Events\SpecialLeaveRequested;
use Spatie\EventSourcing\AggregateRoots\AggregateRoot;
use Spatie\EventSourcing\AggregateRoots\FakeAggregateRoot;
use Spatie\EventSourcing\StoredEvents\ShouldBeStored;
use Tests\TestCase;

/**
 * 承認済みの休暇の取消の申請(段階③c)の業務ルール(休暇の3種の集約の共通のルール)。
 * 取消の申請を出せる条件(承認済み・申請者本人・取消の申請中でない)、承認で休暇が取り消されること、
 * 差戻し・取下げでは承認済みのままなことを、イベント→集約→Commandの結果で確かめる(DB・Eloquent不使用)。
 * 締められた日の拒否は勤怠側のReactorが行う(シナリオテストで確かめる)。
 */
class LeaveCancellationRequestAggregateTest extends TestCase
{
    private const ID = 'leave-request-1';

    private const USER = 'user-1';

    private const APPROVER = 'approver-1';

    private const WORKFLOW = 'wf-cancel-1';

    /** @return array<string, array{0: string}> */
    public static function kinds(): array
    {
        return ['paid' => ['paid'], 'special' => ['special'], 'compensatory' => ['compensatory']];
    }

    /** @param list<ShouldBeStored> $events */
    private function fake(string $kind, array $events): FakeAggregateRoot
    {
        $class = match ($kind) {
            'paid' => PaidLeaveRequestAggregate::class,
            'special' => SpecialLeaveRequestAggregate::class,
            'compensatory' => CompensatoryLeaveRequestAggregate::class,
        };

        return $class::fake(self::ID)->given($events);
    }

    private function requested(string $kind): ShouldBeStored
    {
        return match ($kind) {
            'paid' => new PaidLeaveRequestLifecycleRequested(self::USER, 'full', null, 1.0, self::APPROVER, null, null, null, '2026-08-10', ['2026-08-10']),
            'special' => new SpecialLeaveRequested(self::USER, 1, 'full', null, 1.0, self::APPROVER, null, null, '2026-08-10', ['2026-08-10']),
            'compensatory' => new CompensatoryLeaveRequested(self::USER, 'full', null, 1.0, null, self::APPROVER, null, null, '2026-08-10', ['2026-08-10']),
        };
    }

    private function approved(string $kind): ShouldBeStored
    {
        return match ($kind) {
            'paid' => new PaidLeaveRequestLifecycleApproved(self::APPROVER, self::USER),
            'special' => new SpecialLeaveRequestApproved(self::APPROVER, self::USER, '2026-08-10', true),
            'compensatory' => new CompensatoryLeaveRequestApproved(self::APPROVER, self::USER),
        };
    }

    private function cancellationRequested(string $kind): ShouldBeStored
    {
        return match ($kind) {
            'paid' => new PaidLeaveRequestLifecycleCancellationRequested(self::USER, self::WORKFLOW, self::APPROVER, '予定変更'),
            'special' => new SpecialLeaveRequestCancellationRequested(self::USER, self::WORKFLOW, self::APPROVER, '予定変更'),
            'compensatory' => new CompensatoryLeaveRequestCancellationRequested(self::USER, self::WORKFLOW, self::APPROVER, '予定変更'),
        };
    }

    private function cancellationEnded(string $kind, string $outcome, ?string $by): ShouldBeStored
    {
        return match ($kind) {
            'paid' => new PaidLeaveRequestLifecycleCancellationEnded(self::USER, self::WORKFLOW, $outcome, $by),
            'special' => new SpecialLeaveRequestCancellationEnded(self::USER, self::WORKFLOW, $outcome, $by),
            'compensatory' => new CompensatoryLeaveRequestCancellationEnded(self::USER, self::WORKFLOW, $outcome, $by),
        };
    }

    /** @return class-string<ShouldBeStored> */
    private function cancelledClass(string $kind): string
    {
        return match ($kind) {
            'paid' => PaidLeaveRequestLifecycleCancelled::class,
            'special' => SpecialLeaveRequestCancelled::class,
            'compensatory' => CompensatoryLeaveRequestCancelled::class,
        };
    }

    private function requestCancellation(AggregateRoot $aggregate, string $userId = self::USER): AggregateRoot
    {
        return $aggregate->requestCancellation($userId, self::WORKFLOW, self::APPROVER, '予定変更');
    }

    // ---- 取消の申請を出せる条件 ----

    #[\PHPUnit\Framework\Attributes\DataProvider('kinds')]
    public function test_an_approved_request_can_start_a_cancellation_request(string $kind): void
    {
        $this->fake($kind, [$this->requested($kind), $this->approved($kind)])
            ->when(fn ($aggregate) => $this->requestCancellation($aggregate))
            ->assertRecorded([$this->cancellationRequested($kind)]);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('kinds')]
    public function test_a_request_that_is_not_approved_cannot_start_a_cancellation_request(string $kind): void
    {
        $this->expectException(DomainRuleException::class);

        $this->fake($kind, [$this->requested($kind)])
            ->when(fn ($aggregate) => $this->requestCancellation($aggregate));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('kinds')]
    public function test_a_cancelled_request_cannot_start_a_cancellation_request(string $kind): void
    {
        $this->expectException(DomainRuleException::class);

        $this->fake($kind, [$this->requested($kind), $this->approved($kind)])
            ->when(function ($aggregate) {
                $aggregate->cancel(self::USER, null);

                return $this->requestCancellation($aggregate);
            });
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('kinds')]
    public function test_only_the_applicant_can_start_a_cancellation_request(string $kind): void
    {
        $this->expectException(DomainRuleException::class);

        $this->fake($kind, [$this->requested($kind), $this->approved($kind)])
            ->when(fn ($aggregate) => $this->requestCancellation($aggregate, 'someone-else'));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('kinds')]
    public function test_a_second_cancellation_request_is_rejected_while_one_is_pending(string $kind): void
    {
        $this->expectException(DomainRuleException::class);
        $this->expectExceptionMessage('既に取消を申請中');

        $this->fake($kind, [$this->requested($kind), $this->approved($kind), $this->cancellationRequested($kind)])
            ->when(fn ($aggregate) => $this->requestCancellation($aggregate));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('kinds')]
    public function test_a_new_cancellation_request_is_allowed_after_the_previous_one_was_returned(string $kind): void
    {
        $this->fake($kind, [
            $this->requested($kind), $this->approved($kind), $this->cancellationRequested($kind),
            $this->cancellationEnded($kind, LeaveCancellationRequestStatus::RETURNED, self::APPROVER),
        ])
            ->when(fn ($aggregate) => $this->requestCancellation($aggregate))
            ->assertRecorded([$this->cancellationRequested($kind)]);
    }

    // ---- 承認: 休暇の取消 ----

    #[\PHPUnit\Framework\Attributes\DataProvider('kinds')]
    public function test_approving_the_cancellation_request_ends_it_and_cancels_the_leave_with_the_dedicated_reason(string $kind): void
    {
        $recorded = [];
        $this->fake($kind, [$this->requested($kind), $this->approved($kind), $this->cancellationRequested($kind)])
            ->when(fn ($aggregate) => $aggregate->approveCancellation(self::WORKFLOW, self::APPROVER))
            ->assertRecorded(function (ShouldBeStored $event) use (&$recorded) {
                $recorded[] = $event;
            });

        $this->assertCount(2, $recorded);
        $this->assertEquals($this->cancellationEnded($kind, LeaveCancellationRequestStatus::APPROVED, self::APPROVER), $recorded[0]);
        $this->assertInstanceOf($this->cancelledClass($kind), $recorded[1]);
        $this->assertSame(self::APPROVER, $recorded[1]->cancelledByUserId);
        $this->assertSame('取消の申請の承認による取消', $recorded[1]->reason);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('kinds')]
    public function test_approving_without_a_pending_cancellation_request_is_rejected(string $kind): void
    {
        $this->expectException(DomainRuleException::class);

        $this->fake($kind, [$this->requested($kind), $this->approved($kind)])
            ->when(fn ($aggregate) => $aggregate->approveCancellation(self::WORKFLOW, self::APPROVER));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('kinds')]
    public function test_approving_a_different_workflow_than_the_pending_one_is_rejected(string $kind): void
    {
        $this->expectException(DomainRuleException::class);

        $this->fake($kind, [$this->requested($kind), $this->approved($kind), $this->cancellationRequested($kind)])
            ->when(fn ($aggregate) => $aggregate->approveCancellation('wf-other', self::APPROVER));
    }

    // ---- 差戻し・取下げ: 承認済みのまま ----

    #[\PHPUnit\Framework\Attributes\DataProvider('kinds')]
    public function test_returning_or_withdrawing_only_ends_the_cancellation_request_and_keeps_the_leave_approved(string $kind): void
    {
        foreach ([LeaveCancellationRequestStatus::RETURNED, LeaveCancellationRequestStatus::CANCELLED] as $outcome) {
            $this->fake($kind, [$this->requested($kind), $this->approved($kind), $this->cancellationRequested($kind)])
                ->when(fn ($aggregate) => $aggregate->endCancellationRequest(self::WORKFLOW, $outcome, self::USER))
                ->assertRecorded([$this->cancellationEnded($kind, $outcome, self::USER)])
                ->assertNotRecorded($this->cancelledClass($kind));
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('kinds')]
    public function test_the_end_of_a_cancellation_request_can_only_be_returned_or_cancelled_here(string $kind): void
    {
        $this->expectException(DomainRuleException::class);

        $this->fake($kind, [$this->requested($kind), $this->approved($kind), $this->cancellationRequested($kind)])
            ->when(fn ($aggregate) => $aggregate->endCancellationRequest(self::WORKFLOW, LeaveCancellationRequestStatus::APPROVED, self::USER));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('kinds')]
    public function test_ending_twice_is_rejected_by_the_aggregate(string $kind): void
    {
        $this->expectException(DomainRuleException::class);

        $this->fake($kind, [
            $this->requested($kind), $this->approved($kind), $this->cancellationRequested($kind),
            $this->cancellationEnded($kind, LeaveCancellationRequestStatus::CANCELLED, self::USER),
        ])->when(fn ($aggregate) => $aggregate->endCancellationRequest(self::WORKFLOW, LeaveCancellationRequestStatus::CANCELLED, self::USER));
    }

    // ---- 取消の申請中の状態の判定(Handlerの冪等の判定に使う) ----

    #[\PHPUnit\Framework\Attributes\DataProvider('kinds')]
    public function test_the_pending_state_follows_the_events(string $kind): void
    {
        $pending = [];

        $this->fake($kind, [$this->requested($kind), $this->approved($kind)])->when(function ($aggregate) use (&$pending, $kind) {
            $pending[] = $aggregate->isCancellationPending();
            $aggregate->recordThat($this->cancellationRequested($kind));
            $pending[] = $aggregate->isCancellationPending();
            $pending[] = $aggregate->isCancellationPendingFor(self::WORKFLOW);
            $pending[] = $aggregate->isCancellationPendingFor('wf-other');
            $aggregate->recordThat($this->cancellationEnded($kind, LeaveCancellationRequestStatus::RETURNED, self::USER));
            $pending[] = $aggregate->isCancellationPending();
        });

        $this->assertSame([false, true, true, false, false], $pending);
    }
}
