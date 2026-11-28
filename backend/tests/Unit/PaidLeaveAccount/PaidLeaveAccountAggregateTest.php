<?php

namespace Tests\Unit\PaidLeaveAccount;

use App\Domain\EventSourcing\Exceptions\DomainRuleException;
use App\Domain\PaidLeaveAccount\Aggregates\PaidLeaveAccountAggregate;
use App\Domain\PaidLeaveAccount\Events\PaidLeaveGrantAmountChanged;
use App\Domain\PaidLeaveAccount\Events\PaidLeaveGrantCreated;
use App\Domain\PaidLeaveAccount\Events\PaidLeaveGrantDateChanged;
use App\Domain\PaidLeaveAccount\Events\PaidLeaveGrantExpiryChanged;
use App\Domain\PaidLeaveAccount\Events\PaidLeaveGrantRevoked;
use App\Domain\PaidLeaveAccount\Events\PaidLeaveUsageAllocated;
use App\Domain\PaidLeaveAccount\Events\PaidLeaveUsageAllocationReleased;
use App\Domain\PaidLeaveAccount\Events\PaidLeaveUsageCancelled;
use App\Domain\PaidLeaveAccount\Events\PaidLeaveUsageConfirmed;
use App\Domain\PaidLeaveAccount\Events\PaidLeaveUsageDesignated;
use App\Domain\PaidLeaveSchedule\Aggregates\PaidLeaveScheduleAggregate;
use Tests\TestCase;

/**
 * PaidLeaveAccountAggregateの単体テスト。すべてEvent→Aggregate replay→Commandの結果を
 * 検証する形式で行い、Projection(Eloquent)は一切使わない
 * (docs/changesets/20260906-paid-leave-domain-redesign/spec.md 検証方法)。
 */
class PaidLeaveAccountAggregateTest extends TestCase
{
    private const USER = 'user-1';

    // ---- 集約ID・社員の束縛 ----

    public function test_stream_id_is_derived_from_the_user_id_and_differs_from_it(): void
    {
        $streamId = PaidLeaveAccountAggregate::streamIdFor(self::USER);

        $this->assertNotSame(self::USER, $streamId);
        $this->assertSame($streamId, PaidLeaveAccountAggregate::streamIdFor(self::USER));
        $this->assertNotSame($streamId, PaidLeaveAccountAggregate::streamIdFor('user-2'));
        $this->assertNotSame(
            $streamId,
            PaidLeaveScheduleAggregate::streamIdFor(self::USER),
        );
    }

    public function test_recorded_events_carry_the_bound_user_id(): void
    {
        PaidLeaveAccountAggregate::fake(PaidLeaveAccountAggregate::streamIdFor('user-2'))->forUser('user-2')
            ->when(function (PaidLeaveAccountAggregate $aggregate) {
                $aggregate->grant('g1', '2025-04-01', '2027-04-01', 10.0, null, 'manual');
            })
            ->assertRecorded([
                new PaidLeaveGrantCreated('user-2', 'g1', '2025-04-01', '2027-04-01', 10.0, null, 'manual'),
            ]);
    }

    public function test_operating_without_binding_a_user_is_rejected(): void
    {
        $this->expectException(\LogicException::class);

        PaidLeaveAccountAggregate::fake(self::USER)
            ->when(function (PaidLeaveAccountAggregate $aggregate) {
                $aggregate->grant('g1', '2025-04-01', '2027-04-01', 10.0, null, 'manual');
            });
    }

    // ---- Grant: 初回・後続・順序制約 ----

    public function test_first_grant_is_recorded(): void
    {
        PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->when(function (PaidLeaveAccountAggregate $aggregate) {
                $aggregate->grant('g1', '2025-04-01', '2027-04-01', 10.0, '定期付与', 'manual');
            })
            ->assertRecorded([
                new PaidLeaveGrantCreated(self::USER, 'g1', '2025-04-01', '2027-04-01', 10.0, '定期付与', 'manual'),
            ]);
    }

    public function test_subsequent_grant_after_latest_is_allowed(): void
    {
        PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->given([
                new PaidLeaveGrantCreated(self::USER, 'g1', '2025-04-01', '2027-04-01', 10.0, null, 'manual'),
            ])
            ->when(function (PaidLeaveAccountAggregate $aggregate) {
                $aggregate->grant('g2', '2026-04-01', '2028-04-01', 11.0, null, 'manual');
            })
            ->assertRecorded([
                new PaidLeaveGrantCreated(self::USER, 'g2', '2026-04-01', '2028-04-01', 11.0, null, 'manual'),
            ]);
    }

    public function test_same_day_grant_is_allowed(): void
    {
        // 2026-04-01に半年分10日と1年半分11日の2件を付与できる。
        PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->given([
                new PaidLeaveGrantCreated(self::USER, 'g1', '2026-04-01', '2028-04-01', 10.0, null, 'manual'),
            ])
            ->when(function (PaidLeaveAccountAggregate $aggregate) {
                $aggregate->grant('g2', '2026-04-01', '2028-04-01', 11.0, null, 'manual');
            })
            ->assertRecorded([
                new PaidLeaveGrantCreated(self::USER, 'g2', '2026-04-01', '2028-04-01', 11.0, null, 'manual'),
            ]);
    }

    public function test_grant_with_an_already_recorded_grant_id_is_rejected(): void
    {
        $this->expectException(DomainRuleException::class);
        $this->expectExceptionMessage('すでに記録されています');

        PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->given([
                new PaidLeaveGrantCreated(self::USER, 'g1', '2026-04-01', '2028-04-01', 10.0, null, 'manual'),
            ])
            ->when(function (PaidLeaveAccountAggregate $aggregate) {
                $aggregate->grant('g1', '2027-04-01', '2029-04-01', 12.0, null, 'manual');
            });
    }

    public function test_latest_grant_among_same_day_grants_is_the_one_recorded_last(): void
    {
        // g2(後に記録)が最新。g2は変更できる。
        PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->given([
                new PaidLeaveGrantCreated(self::USER, 'g1', '2026-04-01', '2028-04-01', 10.0, null, 'manual'),
                new PaidLeaveGrantCreated(self::USER, 'g2', '2026-04-01', '2028-04-01', 11.0, null, 'manual'),
            ])
            ->when(function (PaidLeaveAccountAggregate $aggregate) {
                $aggregate->changeGrantAmount('g2', 12.0, '訂正', 'admin-1');
            })
            ->assertRecorded([
                new PaidLeaveGrantAmountChanged(self::USER, 'g2', 12.0, '訂正', 'admin-1'),
            ]);
    }

    public function test_earlier_same_day_grant_cannot_be_revoked_until_the_later_one_is_revoked(): void
    {
        $aggregate = PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->given([
                new PaidLeaveGrantCreated(self::USER, 'g1', '2026-04-01', '2028-04-01', 10.0, null, 'manual'),
                new PaidLeaveGrantCreated(self::USER, 'g2', '2026-04-01', '2028-04-01', 11.0, null, 'manual'),
            ]);

        try {
            $aggregate->when(function (PaidLeaveAccountAggregate $aggregate) {
                $aggregate->revokeGrant('g1', 'admin-1', '訂正');
            });
            $this->fail('先に記録した同日の付与は、後の付与を取り消すまで取り消せない。');
        } catch (DomainRuleException) {
        }

        PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->given([
                new PaidLeaveGrantCreated(self::USER, 'g1', '2026-04-01', '2028-04-01', 10.0, null, 'manual'),
                new PaidLeaveGrantCreated(self::USER, 'g2', '2026-04-01', '2028-04-01', 11.0, null, 'manual'),
                new PaidLeaveGrantRevoked(self::USER, 'g2', 'admin-1', '訂正'),
            ])
            ->when(function (PaidLeaveAccountAggregate $aggregate) {
                $aggregate->revokeGrant('g1', 'admin-1', '訂正');
            })
            ->assertRecorded([
                new PaidLeaveGrantRevoked(self::USER, 'g1', 'admin-1', '訂正'),
            ]);
    }

    public function test_grant_date_can_be_changed_to_the_same_day_as_the_previous_grant(): void
    {
        PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->given([
                new PaidLeaveGrantCreated(self::USER, 'g1', '2026-04-01', '2028-04-01', 10.0, null, 'manual'),
                new PaidLeaveGrantCreated(self::USER, 'g2', '2026-10-01', '2028-10-01', 11.0, null, 'manual'),
            ])
            ->when(function (PaidLeaveAccountAggregate $aggregate) {
                $aggregate->changeGrantDate('g2', '2026-04-01', '訂正', 'admin-1');
            })
            ->assertRecorded([
                new PaidLeaveGrantDateChanged(self::USER, 'g2', '2026-04-01', '訂正', 'admin-1'),
            ]);
    }

    public function test_grant_date_change_before_the_previous_grant_is_rejected(): void
    {
        $this->expectException(DomainRuleException::class);

        PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->given([
                new PaidLeaveGrantCreated(self::USER, 'g1', '2026-04-01', '2028-04-01', 10.0, null, 'manual'),
                new PaidLeaveGrantCreated(self::USER, 'g2', '2026-10-01', '2028-10-01', 11.0, null, 'manual'),
            ])
            ->when(function (PaidLeaveAccountAggregate $aggregate) {
                $aggregate->changeGrantDate('g2', '2026-03-31', '訂正', 'admin-1');
            });
    }

    public function test_usage_is_allocated_from_the_same_day_grant_recorded_first(): void
    {
        // Step 1の同点(有効期限・付与日が同じ)は先に記録したg1(10日)から充当する。
        PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->given([
                new PaidLeaveGrantCreated(self::USER, 'g1', '2026-04-01', '2028-04-01', 10.0, null, 'manual'),
                new PaidLeaveGrantCreated(self::USER, 'g2', '2026-04-01', '2028-04-01', 11.0, null, 'manual'),
                new PaidLeaveUsageDesignated(self::USER, 'u1', 'wf-1', 'day-1', '2026-05-01', 3.0),
            ])
            ->when(function (PaidLeaveAccountAggregate $aggregate) {
                $aggregate->confirmUsage('u1', 'approver-1');
            })
            ->assertRecorded([
                new PaidLeaveUsageConfirmed(self::USER, 'u1', 'approver-1'),
                new PaidLeaveUsageAllocated(self::USER, 'u1', 'g1', 3.0),
            ]);
    }

    public function test_step2_continues_to_the_next_same_day_grant_when_the_first_is_short(): void
    {
        // 使用日2026-05-01に有効な付与は無く、最も近い将来の付与日2026-06-01のg1(3日)→g2(10日)の順に5日を充当する。
        PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->given([
                new PaidLeaveGrantCreated(self::USER, 'g1', '2026-06-01', '2028-06-01', 3.0, null, 'manual'),
                new PaidLeaveGrantCreated(self::USER, 'g2', '2026-06-01', '2028-06-01', 10.0, null, 'manual'),
                new PaidLeaveGrantCreated(self::USER, 'g3', '2026-07-01', '2028-07-01', 10.0, null, 'manual'),
                new PaidLeaveUsageDesignated(self::USER, 'u1', 'wf-1', 'day-1', '2026-05-01', 5.0),
            ])
            ->when(function (PaidLeaveAccountAggregate $aggregate) {
                $aggregate->confirmUsage('u1', 'approver-1');
            })
            ->assertRecorded([
                new PaidLeaveUsageConfirmed(self::USER, 'u1', 'approver-1'),
                new PaidLeaveUsageAllocated(self::USER, 'u1', 'g1', 3.0),
                new PaidLeaveUsageAllocated(self::USER, 'u1', 'g2', 2.0),
            ]);
    }

    public function test_past_dated_grant_is_rejected(): void
    {
        $this->expectException(DomainRuleException::class);

        PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->given([
                new PaidLeaveGrantCreated(self::USER, 'g1', '2025-04-01', '2027-04-01', 10.0, null, 'manual'),
            ])
            ->when(function (PaidLeaveAccountAggregate $aggregate) {
                $aggregate->grant('g2', '2025-01-01', '2027-01-01', 11.0, null, 'manual');
            });
    }

    public function test_overlapping_grant_validity_periods_are_allowed(): void
    {
        // grantedOnは常に増加しているが、expiresOnの前後関係は問わない。
        PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->given([
                new PaidLeaveGrantCreated(self::USER, 'g1', '2025-04-01', '2028-04-01', 10.0, null, 'manual'),
            ])
            ->when(function (PaidLeaveAccountAggregate $aggregate) {
                $aggregate->grant('g2', '2026-04-01', '2027-04-01', 11.0, null, 'manual');
            })
            ->assertRecorded([
                new PaidLeaveGrantCreated(self::USER, 'g2', '2026-04-01', '2027-04-01', 11.0, null, 'manual'),
            ]);
    }

    // ---- Grant: 最新Grantのみ変更・取消 ----

    public function test_latest_grant_amount_change_is_allowed(): void
    {
        PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->given([
                new PaidLeaveGrantCreated(self::USER, 'g1', '2025-04-01', '2027-04-01', 10.0, null, 'manual'),
                new PaidLeaveGrantCreated(self::USER, 'g2', '2026-04-01', '2028-04-01', 11.0, null, 'manual'),
            ])
            ->when(function (PaidLeaveAccountAggregate $aggregate) {
                $aggregate->changeGrantAmount('g2', 12.0, '調整', 'admin-1');
            })
            ->assertRecorded([
                new PaidLeaveGrantAmountChanged(self::USER, 'g2', 12.0, '調整', 'admin-1'),
            ]);
    }

    public function test_non_latest_grant_amount_change_is_rejected(): void
    {
        $this->expectException(DomainRuleException::class);

        PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->given([
                new PaidLeaveGrantCreated(self::USER, 'g1', '2025-04-01', '2027-04-01', 10.0, null, 'manual'),
                new PaidLeaveGrantCreated(self::USER, 'g2', '2026-04-01', '2028-04-01', 11.0, null, 'manual'),
            ])
            ->when(function (PaidLeaveAccountAggregate $aggregate) {
                $aggregate->changeGrantAmount('g1', 12.0, '調整', 'admin-1');
            });
    }

    public function test_latest_grant_date_change_is_allowed(): void
    {
        PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->given([
                new PaidLeaveGrantCreated(self::USER, 'g1', '2025-04-01', '2027-04-01', 10.0, null, 'manual'),
                new PaidLeaveGrantCreated(self::USER, 'g2', '2026-04-01', '2028-04-01', 11.0, null, 'manual'),
            ])
            ->when(function (PaidLeaveAccountAggregate $aggregate) {
                $aggregate->changeGrantDate('g2', '2026-05-01', '訂正', 'admin-1');
            })
            ->assertRecorded([
                new PaidLeaveGrantDateChanged(self::USER, 'g2', '2026-05-01', '訂正', 'admin-1'),
            ]);
    }

    public function test_non_latest_grant_date_change_is_rejected(): void
    {
        $this->expectException(DomainRuleException::class);

        PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->given([
                new PaidLeaveGrantCreated(self::USER, 'g1', '2025-04-01', '2027-04-01', 10.0, null, 'manual'),
                new PaidLeaveGrantCreated(self::USER, 'g2', '2026-04-01', '2028-04-01', 11.0, null, 'manual'),
            ])
            ->when(function (PaidLeaveAccountAggregate $aggregate) {
                $aggregate->changeGrantDate('g1', '2025-05-01', '訂正', 'admin-1');
            });
    }

    public function test_latest_grant_expiry_change_is_allowed(): void
    {
        PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->given([
                new PaidLeaveGrantCreated(self::USER, 'g1', '2025-04-01', '2027-04-01', 10.0, null, 'manual'),
            ])
            ->when(function (PaidLeaveAccountAggregate $aggregate) {
                $aggregate->changeGrantExpiry('g1', '2027-05-01', '延長', 'admin-1');
            })
            ->assertRecorded([
                new PaidLeaveGrantExpiryChanged(self::USER, 'g1', '2027-05-01', '延長', 'admin-1'),
            ]);
    }

    public function test_change_grant_expiry_rejected_when_new_expiry_precedes_own_granted_on(): void
    {
        // Allocation件数0なので短縮チェックは通るが、grantedOn(2025-04-01)より前の
        // expiresOnはgrantedOn<=expiresOnの不変条件に違反するため拒否されるべき。
        $this->expectException(DomainRuleException::class);

        PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->given([
                new PaidLeaveGrantCreated(self::USER, 'g1', '2025-04-01', '2027-04-01', 10.0, null, 'manual'),
            ])
            ->when(function (PaidLeaveAccountAggregate $aggregate) {
                $aggregate->changeGrantExpiry('g1', '2025-01-01', '誤入力', 'admin-1');
            });
    }

    public function test_change_grant_expiry_to_exactly_granted_on_is_allowed(): void
    {
        PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->given([
                new PaidLeaveGrantCreated(self::USER, 'g1', '2025-04-01', '2027-04-01', 10.0, null, 'manual'),
            ])
            ->when(function (PaidLeaveAccountAggregate $aggregate) {
                $aggregate->changeGrantExpiry('g1', '2025-04-01', '短縮', 'admin-1');
            })
            ->assertRecorded([
                new PaidLeaveGrantExpiryChanged(self::USER, 'g1', '2025-04-01', '短縮', 'admin-1'),
            ]);
    }

    public function test_change_grant_date_rejected_when_new_granted_on_exceeds_own_expires_on(): void
    {
        $this->expectException(DomainRuleException::class);

        PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->given([
                new PaidLeaveGrantCreated(self::USER, 'g1', '2025-04-01', '2027-04-01', 10.0, null, 'manual'),
            ])
            ->when(function (PaidLeaveAccountAggregate $aggregate) {
                $aggregate->changeGrantDate('g1', '2027-05-01', '誤入力', 'admin-1');
            });
    }

    public function test_change_grant_date_to_exactly_own_expires_on_is_allowed(): void
    {
        PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->given([
                new PaidLeaveGrantCreated(self::USER, 'g1', '2025-04-01', '2027-04-01', 10.0, null, 'manual'),
            ])
            ->when(function (PaidLeaveAccountAggregate $aggregate) {
                $aggregate->changeGrantDate('g1', '2027-04-01', '訂正', 'admin-1');
            })
            ->assertRecorded([
                new PaidLeaveGrantDateChanged(self::USER, 'g1', '2027-04-01', '訂正', 'admin-1'),
            ]);
    }

    // ---- Grant: 取消(スタック解除) ----

    public function test_latest_grant_revoke_releases_no_allocations_when_none_exist(): void
    {
        PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->given([
                new PaidLeaveGrantCreated(self::USER, 'g1', '2025-04-01', '2027-04-01', 10.0, null, 'manual'),
            ])
            ->when(function (PaidLeaveAccountAggregate $aggregate) {
                $aggregate->revokeGrant('g1', 'admin-1', '誤付与');
            })
            ->assertRecorded([
                new PaidLeaveGrantRevoked(self::USER, 'g1', 'admin-1', '誤付与'),
            ]);
    }

    public function test_revoking_latest_grant_makes_previous_grant_latest_again(): void
    {
        PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->given([
                new PaidLeaveGrantCreated(self::USER, 'g1', '2025-04-01', '2027-04-01', 10.0, null, 'manual'),
                new PaidLeaveGrantCreated(self::USER, 'g2', '2026-04-01', '2028-04-01', 11.0, null, 'manual'),
            ])
            ->when(function (PaidLeaveAccountAggregate $aggregate) {
                $aggregate->revokeGrant('g2', 'admin-1', null);
                // g2取消後はg1が最新となり、変更可能になる。
                $aggregate->changeGrantAmount('g1', 9.0, null, 'admin-1');
            })
            ->assertRecorded([
                new PaidLeaveGrantRevoked(self::USER, 'g2', 'admin-1', null),
                new PaidLeaveGrantAmountChanged(self::USER, 'g1', 9.0, null, 'admin-1'),
            ]);
    }

    public function test_consecutive_revokes_are_allowed(): void
    {
        PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->given([
                new PaidLeaveGrantCreated(self::USER, 'g1', '2025-04-01', '2027-04-01', 10.0, null, 'manual'),
                new PaidLeaveGrantCreated(self::USER, 'g2', '2026-04-01', '2028-04-01', 11.0, null, 'manual'),
            ])
            ->when(function (PaidLeaveAccountAggregate $aggregate) {
                $aggregate->revokeGrant('g2', 'admin-1', null);
                $aggregate->revokeGrant('g1', 'admin-1', null);
            })
            ->assertRecorded([
                new PaidLeaveGrantRevoked(self::USER, 'g2', 'admin-1', null),
                new PaidLeaveGrantRevoked(self::USER, 'g1', 'admin-1', null),
            ]);
    }

    // ---- Grant: 増額・減額 ----

    public function test_grant_amount_increase_is_allowed(): void
    {
        PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->given([
                new PaidLeaveGrantCreated(self::USER, 'g1', '2025-04-01', '2027-04-01', 10.0, null, 'manual'),
            ])
            ->when(function (PaidLeaveAccountAggregate $aggregate) {
                $aggregate->changeGrantAmount('g1', 15.0, null, 'admin-1');
            })
            ->assertRecorded([
                new PaidLeaveGrantAmountChanged(self::USER, 'g1', 15.0, null, 'admin-1'),
            ]);
    }

    public function test_grant_amount_decrease_below_allocated_is_rejected(): void
    {
        $this->expectException(DomainRuleException::class);

        PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->given([
                new PaidLeaveGrantCreated(self::USER, 'g1', '2025-04-01', '2027-04-01', 10.0, null, 'manual'),
                new PaidLeaveUsageDesignated(self::USER, 'u1', null, null, '2025-05-01', 5.0),
                new PaidLeaveUsageConfirmed(self::USER, 'u1', 'admin-1'),
                new PaidLeaveUsageAllocated(self::USER, 'u1', 'g1', 5.0),
            ])
            ->when(function (PaidLeaveAccountAggregate $aggregate) {
                $aggregate->changeGrantAmount('g1', 4.0, null, 'admin-1');
            });
    }

    public function test_grant_amount_decrease_to_exactly_allocated_is_allowed(): void
    {
        PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->given([
                new PaidLeaveGrantCreated(self::USER, 'g1', '2025-04-01', '2027-04-01', 10.0, null, 'manual'),
                new PaidLeaveUsageDesignated(self::USER, 'u1', null, null, '2025-05-01', 5.0),
                new PaidLeaveUsageConfirmed(self::USER, 'u1', 'admin-1'),
                new PaidLeaveUsageAllocated(self::USER, 'u1', 'g1', 5.0),
            ])
            ->when(function (PaidLeaveAccountAggregate $aggregate) {
                $aggregate->changeGrantAmount('g1', 5.0, null, 'admin-1');
            })
            ->assertRecorded([
                new PaidLeaveGrantAmountChanged(self::USER, 'g1', 5.0, null, 'admin-1'),
            ]);
    }

    public function test_grant_amount_change_to_the_same_days_records_no_event(): void
    {
        PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->given([
                new PaidLeaveGrantCreated(self::USER, 'g1', '2025-04-01', '2027-04-01', 10.0, null, 'manual'),
            ])
            ->when(function (PaidLeaveAccountAggregate $aggregate) {
                $aggregate->changeGrantAmount('g1', 10.0, '同じ', 'admin-1');
            })
            ->assertNothingRecorded();
    }

    public function test_grant_amount_change_of_a_revoked_grant_is_rejected(): void
    {
        $this->expectException(DomainRuleException::class);

        PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->given([
                new PaidLeaveGrantCreated(self::USER, 'g1', '2025-04-01', '2027-04-01', 10.0, null, 'manual'),
                new PaidLeaveGrantRevoked(self::USER, 'g1', 'admin-1', null),
            ])
            ->when(function (PaidLeaveAccountAggregate $aggregate) {
                $aggregate->changeGrantAmount('g1', 12.0, null, 'admin-1');
            });
    }

    // ---- Grant: 最新の非取消付与のID(画面の is_latest) ----

    public function test_latest_active_grant_id_is_the_latest_granted_on_and_the_last_recorded_among_the_same_day(): void
    {
        $aggregate = PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->given([
                new PaidLeaveGrantCreated(self::USER, 'g1', '2026-04-01', '2028-04-01', 10.0, null, 'manual'),
                new PaidLeaveGrantCreated(self::USER, 'g2', '2026-04-01', '2028-04-01', 11.0, null, 'manual'),
                new PaidLeaveGrantCreated(self::USER, 'g0', '2025-04-01', '2027-04-01', 10.0, null, 'manual'),
            ])->aggregateRoot();

        $this->assertSame('g2', $aggregate->latestActiveGrantId());
    }

    public function test_latest_active_grant_id_skips_revoked_grants_and_is_null_without_active_grants(): void
    {
        $aggregate = PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->given([
                new PaidLeaveGrantCreated(self::USER, 'g1', '2025-04-01', '2027-04-01', 10.0, null, 'manual'),
                new PaidLeaveGrantCreated(self::USER, 'g2', '2026-04-01', '2028-04-01', 11.0, null, 'manual'),
                new PaidLeaveGrantRevoked(self::USER, 'g2', 'admin-1', null),
            ])->aggregateRoot();

        $this->assertSame('g1', $aggregate->latestActiveGrantId());

        $none = PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)->aggregateRoot();
        $this->assertNull($none->latestActiveGrantId());
    }

    // ---- Grant: 有効期限短縮・延長 ----

    public function test_expiry_shortening_with_zero_allocations_is_allowed(): void
    {
        PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->given([
                new PaidLeaveGrantCreated(self::USER, 'g1', '2025-04-01', '2027-04-01', 10.0, null, 'manual'),
            ])
            ->when(function (PaidLeaveAccountAggregate $aggregate) {
                $aggregate->changeGrantExpiry('g1', '2026-04-01', '短縮', 'admin-1');
            })
            ->assertRecorded([
                new PaidLeaveGrantExpiryChanged(self::USER, 'g1', '2026-04-01', '短縮', 'admin-1'),
            ]);
    }

    public function test_expiry_shortening_with_allocations_is_rejected(): void
    {
        $this->expectException(DomainRuleException::class);

        PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->given([
                new PaidLeaveGrantCreated(self::USER, 'g1', '2025-04-01', '2027-04-01', 10.0, null, 'manual'),
                new PaidLeaveUsageDesignated(self::USER, 'u1', null, null, '2025-05-01', 5.0),
                new PaidLeaveUsageConfirmed(self::USER, 'u1', 'admin-1'),
                new PaidLeaveUsageAllocated(self::USER, 'u1', 'g1', 5.0),
            ])
            ->when(function (PaidLeaveAccountAggregate $aggregate) {
                $aggregate->changeGrantExpiry('g1', '2026-04-01', '短縮', 'admin-1');
            });
    }

    // ---- Usage: 申請・確定・取消 ----

    public function test_usage_is_designated_on_request(): void
    {
        PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->given([
                new PaidLeaveGrantCreated(self::USER, 'g1', '2025-04-01', '2027-04-01', 10.0, null, 'manual'),
            ])
            ->when(function (PaidLeaveAccountAggregate $aggregate) {
                $aggregate->designateUsage('u1', 'wf-1', 'day-1', '2025-05-01', 1.0, 'full');
            })
            ->assertRecorded([
                new PaidLeaveUsageDesignated(self::USER, 'u1', 'wf-1', 'day-1', '2025-05-01', 1.0),
            ]);
    }

    public function test_half_day_usage_is_designated(): void
    {
        PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->given([
                new PaidLeaveGrantCreated(self::USER, 'g1', '2025-04-01', '2027-04-01', 10.0, null, 'manual'),
            ])
            ->when(function (PaidLeaveAccountAggregate $aggregate) {
                $aggregate->designateUsage('u1', 'wf-1', 'day-1', '2025-05-01', 0.5, 'am_half');
            })
            ->assertRecorded([
                new PaidLeaveUsageDesignated(self::USER, 'u1', 'wf-1', 'day-1', '2025-05-01', 0.5, 'am_half'),
            ]);
    }

    public function test_cancel_of_unconfirmed_usage_is_allowed(): void
    {
        PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->given([
                new PaidLeaveGrantCreated(self::USER, 'g1', '2025-04-01', '2027-04-01', 10.0, null, 'manual'),
                new PaidLeaveUsageDesignated(self::USER, 'u1', 'wf-1', 'day-1', '2025-05-01', 1.0),
            ])
            ->when(function (PaidLeaveAccountAggregate $aggregate) {
                $aggregate->cancelUsage('u1', 'user-1', '取下げ');
            })
            ->assertRecorded([
                new PaidLeaveUsageCancelled(self::USER, 'u1', 'user-1', '取下げ'),
            ]);
    }

    public function test_resubmission_creates_a_new_usage_never_reuses(): void
    {
        PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->given([
                new PaidLeaveGrantCreated(self::USER, 'g1', '2025-04-01', '2027-04-01', 10.0, null, 'manual'),
                new PaidLeaveUsageDesignated(self::USER, 'u1', 'wf-1', 'day-1', '2025-05-01', 1.0),
                new PaidLeaveUsageCancelled(self::USER, 'u1', 'user-1', '差戻し'),
            ])
            ->when(function (PaidLeaveAccountAggregate $aggregate) {
                $aggregate->designateUsage('u2', 'wf-2', 'day-1', '2025-05-01', 1.0, 'full');
            })
            ->assertRecorded([
                new PaidLeaveUsageDesignated(self::USER, 'u2', 'wf-2', 'day-1', '2025-05-01', 1.0),
            ]);
    }

    public function test_confirm_on_approval_allocates(): void
    {
        PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->given([
                new PaidLeaveGrantCreated(self::USER, 'g1', '2025-04-01', '2027-04-01', 10.0, null, 'manual'),
                new PaidLeaveUsageDesignated(self::USER, 'u1', 'wf-1', 'day-1', '2025-05-01', 1.0),
            ])
            ->when(function (PaidLeaveAccountAggregate $aggregate) {
                $aggregate->confirmUsage('u1', 'approver-1');
            })
            ->assertRecorded([
                new PaidLeaveUsageConfirmed(self::USER, 'u1', 'approver-1'),
                new PaidLeaveUsageAllocated(self::USER, 'u1', 'g1', 1.0),
            ]);
    }

    // ---- Allocation: Grant選択順序 ----

    public function test_usedon_valid_grant_selected_by_nearest_expiry(): void
    {
        PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->given([
                new PaidLeaveGrantCreated(self::USER, 'g1', '2024-04-01', '2026-04-01', 10.0, null, 'manual'),
                new PaidLeaveGrantCreated(self::USER, 'g2', '2025-04-01', '2027-04-01', 10.0, null, 'manual'),
                new PaidLeaveUsageDesignated(self::USER, 'u1', 'wf-1', 'day-1', '2025-05-01', 3.0),
            ])
            ->when(function (PaidLeaveAccountAggregate $aggregate) {
                $aggregate->confirmUsage('u1', 'approver-1');
            })
            ->assertRecorded([
                new PaidLeaveUsageConfirmed(self::USER, 'u1', 'approver-1'),
                // 2026-04-01失効のg1の方がexpiresOnが近いため優先充当される。
                new PaidLeaveUsageAllocated(self::USER, 'u1', 'g1', 3.0),
            ]);
    }

    public function test_usedon_valid_grant_despite_now_calendar_expired(): void
    {
        // 現在の暦日ではg1は失効しているが、usedOn時点では有効だったため充当対象になる。
        PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->given([
                new PaidLeaveGrantCreated(self::USER, 'g1', '2020-04-01', '2022-04-01', 10.0, null, 'manual'),
                new PaidLeaveUsageDesignated(self::USER, 'u1', 'wf-1', 'day-1', '2021-05-01', 3.0),
            ])
            ->when(function (PaidLeaveAccountAggregate $aggregate) {
                $aggregate->confirmUsage('u1', 'approver-1');
            })
            ->assertRecorded([
                new PaidLeaveUsageConfirmed(self::USER, 'u1', 'approver-1'),
                new PaidLeaveUsageAllocated(self::USER, 'u1', 'g1', 3.0),
            ]);
    }

    public function test_usage_spans_multiple_grants(): void
    {
        PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->given([
                new PaidLeaveGrantCreated(self::USER, 'g1', '2024-04-01', '2025-06-01', 2.0, null, 'manual'),
                new PaidLeaveGrantCreated(self::USER, 'g2', '2025-04-01', '2027-04-01', 10.0, null, 'manual'),
                new PaidLeaveUsageDesignated(self::USER, 'u1', 'wf-1', 'day-1', '2025-05-01', 5.0),
            ])
            ->when(function (PaidLeaveAccountAggregate $aggregate) {
                $aggregate->confirmUsage('u1', 'approver-1');
            })
            ->assertRecorded([
                new PaidLeaveUsageConfirmed(self::USER, 'u1', 'approver-1'),
                new PaidLeaveUsageAllocated(self::USER, 'u1', 'g1', 2.0),
                new PaidLeaveUsageAllocated(self::USER, 'u1', 'g2', 3.0),
            ]);
    }

    public function test_exactly_one_nearest_future_grant_only(): void
    {
        // usedOnより後に付与された g2(近い) / g3(遠い) のうち g2 のみが対象。
        PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->given([
                new PaidLeaveGrantCreated(self::USER, 'g1', '2024-04-01', '2025-01-01', 1.0, null, 'manual'),
                new PaidLeaveGrantCreated(self::USER, 'g2', '2025-06-01', '2027-06-01', 10.0, null, 'manual'),
                new PaidLeaveGrantCreated(self::USER, 'g3', '2025-07-01', '2027-07-01', 10.0, null, 'manual'),
                new PaidLeaveUsageDesignated(self::USER, 'u1', 'wf-1', 'day-1', '2025-05-01', 3.0),
            ])
            ->when(function (PaidLeaveAccountAggregate $aggregate) {
                $aggregate->confirmUsage('u1', 'approver-1');
            })
            ->assertRecorded([
                new PaidLeaveUsageConfirmed(self::USER, 'u1', 'approver-1'),
                new PaidLeaveUsageAllocated(self::USER, 'u1', 'g2', 3.0),
            ]);
    }

    public function test_confirm_succeeds_when_balance_is_insufficient_and_allocates_only_the_available_part(): void
    {
        // 論点17改訂: 残数不足でも承認は拒否せず、充当できた分(1.0)だけ充当し、残り(2.0)は未充当のまま残す。
        PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->given([
                new PaidLeaveGrantCreated(self::USER, 'g1', '2025-04-01', '2027-04-01', 1.0, null, 'manual'),
                new PaidLeaveUsageDesignated(self::USER, 'u1', 'wf-1', 'day-1', '2025-05-01', 3.0),
            ])
            ->when(function (PaidLeaveAccountAggregate $aggregate) {
                $aggregate->confirmUsage('u1', 'approver-1');
            })
            ->assertRecorded([
                new PaidLeaveUsageConfirmed(self::USER, 'u1', 'approver-1'),
                new PaidLeaveUsageAllocated(self::USER, 'u1', 'g1', 1.0),
            ]);
    }

    public function test_remainder_left_unallocated_without_failing_confirm(): void
    {
        PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->given([
                new PaidLeaveGrantCreated(self::USER, 'g1', '2024-04-01', '2025-01-01', 1.0, null, 'manual'),
                new PaidLeaveUsageDesignated(self::USER, 'u1', 'wf-1', 'day-1', '2025-05-01', 3.0),
            ])
            ->when(function (PaidLeaveAccountAggregate $aggregate) {
                $aggregate->confirmUsage('u1', 'approver-1');
            })
            ->assertRecorded([
                new PaidLeaveUsageConfirmed(self::USER, 'u1', 'approver-1'),
            ]);
    }

    // ---- Allocation: 自動再Allocation ----

    public function test_grant_increase_triggers_auto_allocation_of_unallocated_usages(): void
    {
        PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->given([
                new PaidLeaveGrantCreated(self::USER, 'g1', '2024-04-01', '2026-04-01', 1.0, null, 'manual'),
                new PaidLeaveUsageDesignated(self::USER, 'u1', 'wf-1', 'day-1', '2025-05-01', 3.0),
                new PaidLeaveUsageConfirmed(self::USER, 'u1', 'approver-1'),
                new PaidLeaveUsageAllocated(self::USER, 'u1', 'g1', 1.0),
            ])
            ->when(function (PaidLeaveAccountAggregate $aggregate) {
                $aggregate->changeGrantAmount('g1', 4.0, '増額', 'admin-1');
            })
            ->assertRecorded([
                new PaidLeaveGrantAmountChanged(self::USER, 'g1', 4.0, '増額', 'admin-1'),
                new PaidLeaveUsageAllocated(self::USER, 'u1', 'g1', 2.0),
            ]);
    }

    public function test_new_grant_itself_does_not_allocate(): void
    {
        PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->given([
                new PaidLeaveGrantCreated(self::USER, 'g1', '2024-04-01', '2025-01-01', 1.0, null, 'manual'),
                new PaidLeaveUsageDesignated(self::USER, 'u1', 'wf-1', 'day-1', '2025-05-01', 3.0),
                new PaidLeaveUsageConfirmed(self::USER, 'u1', 'approver-1'),
            ])
            ->when(function (PaidLeaveAccountAggregate $aggregate) {
                $aggregate->grant('g2', '2025-06-01', '2027-06-01', 10.0, null, 'manual');
            })
            ->assertRecorded([
                // 付与時の未充当の充当は Reactor が allocateUnallocatedOnGrant() で行う(論点19 決定10-1)。
                new PaidLeaveGrantCreated(self::USER, 'g2', '2025-06-01', '2027-06-01', 10.0, null, 'manual'),
            ]);
    }

    public function test_expiry_extension_triggers_auto_allocation(): void
    {
        PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->given([
                new PaidLeaveGrantCreated(self::USER, 'g1', '2024-04-01', '2025-01-01', 5.0, null, 'manual'),
                new PaidLeaveUsageDesignated(self::USER, 'u1', 'wf-1', 'day-1', '2025-05-01', 3.0),
                new PaidLeaveUsageConfirmed(self::USER, 'u1', 'approver-1'),
            ])
            ->when(function (PaidLeaveAccountAggregate $aggregate) {
                // g1のexpiresOnをusedOnより後まで延長 -> usedOn時点でも有効になり充当対象になる。
                $aggregate->changeGrantExpiry('g1', '2027-01-01', '延長', 'admin-1');
            })
            ->assertRecorded([
                new PaidLeaveGrantExpiryChanged(self::USER, 'g1', '2027-01-01', '延長', 'admin-1'),
                new PaidLeaveUsageAllocated(self::USER, 'u1', 'g1', 3.0),
            ]);
    }

    public function test_usage_cancellation_frees_allocation_and_triggers_auto_allocation_for_others(): void
    {
        PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->given([
                new PaidLeaveGrantCreated(self::USER, 'g1', '2024-04-01', '2027-04-01', 3.0, null, 'manual'),
                new PaidLeaveUsageDesignated(self::USER, 'u1', 'wf-1', 'day-1', '2025-05-01', 3.0),
                new PaidLeaveUsageConfirmed(self::USER, 'u1', 'approver-1'),
                new PaidLeaveUsageAllocated(self::USER, 'u1', 'g1', 3.0),
                new PaidLeaveUsageDesignated(self::USER, 'u2', 'wf-2', 'day-2', '2025-06-01', 2.0),
                new PaidLeaveUsageConfirmed(self::USER, 'u2', 'approver-1'),
            ])
            ->when(function (PaidLeaveAccountAggregate $aggregate) {
                $aggregate->cancelUsage('u1', 'user-1', '取消申請承認');
            })
            ->assertRecorded([
                new PaidLeaveUsageAllocationReleased(self::USER, 'u1', 'g1', 3.0),
                new PaidLeaveUsageCancelled(self::USER, 'u1', 'user-1', '取消申請承認'),
                new PaidLeaveUsageAllocated(self::USER, 'u2', 'g1', 2.0),
            ]);
    }

    public function test_auto_allocation_processes_by_usedon_ascending(): void
    {
        // u2の方が後に確定されたが usedOn は u1 より早いため、u2 が先に充当される。
        PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->given([
                new PaidLeaveGrantCreated(self::USER, 'g1', '2024-04-01', '2027-04-01', 2.0, null, 'manual'),
                new PaidLeaveUsageDesignated(self::USER, 'u1', 'wf-1', 'day-1', '2025-06-01', 2.0),
                new PaidLeaveUsageDesignated(self::USER, 'u2', 'wf-2', 'day-2', '2025-05-01', 2.0),
            ])
            ->when(function (PaidLeaveAccountAggregate $aggregate) {
                $aggregate->confirmUsage('u1', 'approver-1');
                $aggregate->confirmUsage('u2', 'approver-1');
            })
            ->assertRecorded([
                new PaidLeaveUsageConfirmed(self::USER, 'u1', 'approver-1'),
                new PaidLeaveUsageAllocated(self::USER, 'u1', 'g1', 2.0),
                new PaidLeaveUsageConfirmed(self::USER, 'u2', 'approver-1'),
                // g1は既にu1へ全量充当済みのため、u2は充当されないまま残る。
            ]);
    }

    public function test_confirm_succeeds_without_reallocating_when_existing_allocation_leaves_no_balance(): void
    {
        // 論点17改訂: u2はu1よりusedOnが早いが、g1に空きがないため既存のu1へのAllocationは組み替えず、
        // 残数不足でも承認は拒否せず、u2は未充当のまま確定する。
        PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->given([
                new PaidLeaveGrantCreated(self::USER, 'g1', '2024-04-01', '2027-04-01', 2.0, null, 'manual'),
                new PaidLeaveUsageDesignated(self::USER, 'u1', 'wf-1', 'day-1', '2025-06-01', 2.0),
                new PaidLeaveUsageConfirmed(self::USER, 'u1', 'approver-1'),
                new PaidLeaveUsageAllocated(self::USER, 'u1', 'g1', 2.0),
            ])
            ->when(function (PaidLeaveAccountAggregate $aggregate) {
                $aggregate->designateUsage('u2', 'wf-2', 'day-2', '2025-05-01', 1.0, 'full');
                $aggregate->confirmUsage('u2', 'approver-1');
            })
            ->assertRecorded([
                new PaidLeaveUsageDesignated(self::USER, 'u2', 'wf-2', 'day-2', '2025-05-01', 1.0),
                new PaidLeaveUsageConfirmed(self::USER, 'u2', 'approver-1'),
            ]);
    }

    public function test_later_created_but_earlier_usedon_usage_does_not_reshuffle_allocated_later_usage(): void
    {
        PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->given([
                new PaidLeaveGrantCreated(self::USER, 'g1', '2024-04-01', '2027-04-01', 2.0, null, 'manual'),
                new PaidLeaveUsageDesignated(self::USER, 'u1', 'wf-1', 'day-1', '2025-06-01', 2.0),
                new PaidLeaveUsageConfirmed(self::USER, 'u1', 'approver-1'),
                new PaidLeaveUsageAllocated(self::USER, 'u1', 'g1', 2.0),
            ])
            ->when(function (PaidLeaveAccountAggregate $aggregate) {
                // u2はu1よりusedOnが早いが、g1に空きがないため既存のu1へのAllocationは
                // 組み替えられず、u2は未充当のまま残る。
                $aggregate->designateUsage('u2', 'wf-2', 'day-2', '2025-05-01', 1.0, 'full');
                $aggregate->confirmUsage('u2', 'approver-1');
            })
            ->assertRecorded([
                new PaidLeaveUsageDesignated(self::USER, 'u2', 'wf-2', 'day-2', '2025-05-01', 1.0),
                new PaidLeaveUsageConfirmed(self::USER, 'u2', 'approver-1'),
            ]);
    }

    public function test_grant_revoke_releases_all_its_allocations_without_touching_usage_record(): void
    {
        PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->given([
                new PaidLeaveGrantCreated(self::USER, 'g1', '2024-04-01', '2027-04-01', 3.0, null, 'manual'),
                new PaidLeaveUsageDesignated(self::USER, 'u1', 'wf-1', 'day-1', '2025-05-01', 3.0),
                new PaidLeaveUsageConfirmed(self::USER, 'u1', 'approver-1'),
                new PaidLeaveUsageAllocated(self::USER, 'u1', 'g1', 3.0),
            ])
            ->when(function (PaidLeaveAccountAggregate $aggregate) {
                $aggregate->revokeGrant('g1', 'admin-1', '誤付与取消');
            })
            ->assertRecorded([
                new PaidLeaveUsageAllocationReleased(self::USER, 'u1', 'g1', 3.0),
                new PaidLeaveGrantRevoked(self::USER, 'g1', 'admin-1', '誤付与取消'),
                // Usage自体(u1)へのCancelled/Confirmed等は一切発行されない。
            ]);
    }

    public function test_revoking_grant_then_reallocating_never_retargets_revoked_grant(): void
    {
        PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->given([
                new PaidLeaveGrantCreated(self::USER, 'g1', '2024-04-01', '2027-04-01', 3.0, null, 'manual'),
                new PaidLeaveUsageDesignated(self::USER, 'u1', 'wf-1', 'day-1', '2025-05-01', 3.0),
                new PaidLeaveUsageConfirmed(self::USER, 'u1', 'approver-1'),
                new PaidLeaveUsageAllocated(self::USER, 'u1', 'g1', 3.0),
                new PaidLeaveUsageAllocationReleased(self::USER, 'u1', 'g1', 3.0),
                new PaidLeaveGrantRevoked(self::USER, 'g1', 'admin-1', '誤付与取消'),
                new PaidLeaveGrantCreated(self::USER, 'g2', '2025-06-01', '2027-06-01', 5.0, null, 'manual'),
            ])
            ->when(function (PaidLeaveAccountAggregate $aggregate) {
                // 新たにg2が付与されたとき、取消済みg1は対象に入らずg2へ充当される。
                $aggregate->allocateUnallocatedOnGrant('g2');
            })
            ->assertRecorded([
                new PaidLeaveUsageAllocated(self::USER, 'u1', 'g2', 3.0),
            ]);
    }

    // ---- 付与時の未充当の充当(論点19 決定10-1) ----

    public function test_allocate_on_grant_allocates_oldest_confirmed_first_within_the_grant_remaining(): void
    {
        PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->given([
                new PaidLeaveUsageDesignated(self::USER, 'u1', null, null, '2025-05-02', 2.0),
                new PaidLeaveUsageDesignated(self::USER, 'u2', null, null, '2025-05-01', 2.0),
                // 確定は u2 が先(対象日はu1の方が後だが、確定の古い順)
                new PaidLeaveUsageConfirmed(self::USER, 'u2', 'a1'),
                new PaidLeaveUsageConfirmed(self::USER, 'u1', 'a1'),
                new PaidLeaveGrantCreated(self::USER, 'g1', '2026-01-01', '2026-01-31', 3.0, null, 'manual'),
            ])
            ->when(fn (PaidLeaveAccountAggregate $a) => $a->allocateUnallocatedOnGrant('g1'))
            ->assertRecorded([
                // 有効期間(2026-01)と対象日(2025-05)の関係は問わない。残り3日: u2に2日、u1に1日。
                new PaidLeaveUsageAllocated(self::USER, 'u2', 'g1', 2.0),
                new PaidLeaveUsageAllocated(self::USER, 'u1', 'g1', 1.0),
            ]);
    }

    public function test_allocate_on_grant_only_allocates_the_shortfall_of_partly_allocated_usage(): void
    {
        PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->given([
                new PaidLeaveGrantCreated(self::USER, 'g1', '2025-04-01', '2027-04-01', 1.0, null, 'manual'),
                new PaidLeaveUsageDesignated(self::USER, 'u1', null, null, '2025-05-01', 3.0),
                new PaidLeaveUsageConfirmed(self::USER, 'u1', 'a1'),
                new PaidLeaveUsageAllocated(self::USER, 'u1', 'g1', 1.0),
                new PaidLeaveGrantCreated(self::USER, 'g2', '2025-06-01', '2027-06-01', 10.0, null, 'manual'),
            ])
            ->when(fn (PaidLeaveAccountAggregate $a) => $a->allocateUnallocatedOnGrant('g2'))
            ->assertRecorded([new PaidLeaveUsageAllocated(self::USER, 'u1', 'g2', 2.0)]);
    }

    public function test_allocate_on_grant_skips_fully_allocated_cancelled_and_unconfirmed_usages(): void
    {
        PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->given([
                new PaidLeaveGrantCreated(self::USER, 'g1', '2025-04-01', '2027-04-01', 10.0, null, 'manual'),
                new PaidLeaveUsageDesignated(self::USER, 'full', null, null, '2025-05-01', 1.0),
                new PaidLeaveUsageConfirmed(self::USER, 'full', 'a1'),
                new PaidLeaveUsageAllocated(self::USER, 'full', 'g1', 1.0),
                new PaidLeaveUsageDesignated(self::USER, 'cancelled', null, null, '2025-05-02', 1.0),
                new PaidLeaveUsageConfirmed(self::USER, 'cancelled', 'a1'),
                new PaidLeaveUsageCancelled(self::USER, 'cancelled', 'a1', null),
                new PaidLeaveUsageDesignated(self::USER, 'unconfirmed', null, null, '2025-05-03', 1.0),
            ])
            ->when(fn (PaidLeaveAccountAggregate $a) => $a->allocateUnallocatedOnGrant('g1'))
            ->assertNothingRecorded();
    }

    public function test_allocate_on_grant_is_idempotent_and_ignores_unknown_or_revoked_grants(): void
    {
        PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->given([
                new PaidLeaveGrantCreated(self::USER, 'g1', '2025-04-01', '2027-04-01', 10.0, null, 'manual'),
                new PaidLeaveUsageDesignated(self::USER, 'u1', null, null, '2025-05-01', 2.0),
                new PaidLeaveUsageConfirmed(self::USER, 'u1', 'a1'),
                new PaidLeaveUsageAllocated(self::USER, 'u1', 'g1', 2.0),
                new PaidLeaveGrantCreated(self::USER, 'g2', '2025-06-01', '2027-06-01', 10.0, null, 'manual'),
                new PaidLeaveGrantRevoked(self::USER, 'g2', 'admin-1', null),
            ])
            ->when(function (PaidLeaveAccountAggregate $a) {
                $a->allocateUnallocatedOnGrant('g1');
                $a->allocateUnallocatedOnGrant('g2');
                $a->allocateUnallocatedOnGrant('missing');
            })
            ->assertNothingRecorded();
    }

    public function test_allocate_on_grant_leaves_the_rest_unallocated_when_the_grant_runs_out(): void
    {
        PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->given([
                new PaidLeaveUsageDesignated(self::USER, 'u1', null, null, '2025-05-01', 3.0),
                new PaidLeaveUsageConfirmed(self::USER, 'u1', 'a1'),
                new PaidLeaveGrantCreated(self::USER, 'g1', '2026-01-01', '2027-01-01', 1.5, null, 'manual'),
            ])
            ->when(fn (PaidLeaveAccountAggregate $a) => $a->allocateUnallocatedOnGrant('g1'))
            ->assertRecorded([new PaidLeaveUsageAllocated(self::USER, 'u1', 'g1', 1.5)]);
    }

    // ---- Usage: 申請ID→usageId・状態の問い合わせ ----

    /**
     * 与えたイベントを適用した後にAggregateの問い合わせを行い、その結果を返す。
     *
     * @param  object[]  $events
     */
    private function queryAfter(array $events, callable $query): mixed
    {
        $result = null;

        PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->given($events)
            ->when(function (PaidLeaveAccountAggregate $aggregate) use ($query, &$result) {
                $result = $query($aggregate);
            });

        return $result;
    }

    public function test_usage_id_for_request_date_returns_the_designated_usage(): void
    {
        $events = [
            new PaidLeaveGrantCreated(self::USER, 'g1', '2025-04-01', '2027-04-01', 10.0, null, 'manual'),
            new PaidLeaveUsageDesignated(self::USER, 'u1', 'wf-1', 'day-1', '2025-05-01', 1.0, 'full', 'pr-1'),
        ];

        $this->assertSame('u1', $this->queryAfter($events, fn (PaidLeaveAccountAggregate $a) => $a->usageIdForRequestDate('pr-1', '2025-05-01')));
        $this->assertNull($this->queryAfter($events, fn (PaidLeaveAccountAggregate $a) => $a->usageIdForRequestDate('pr-unknown', '2025-05-01')));
    }

    public function test_usage_id_for_request_date_still_returns_cancelled_usage_and_latest_after_redesignation(): void
    {
        $cancelled = [
            new PaidLeaveGrantCreated(self::USER, 'g1', '2025-04-01', '2027-04-01', 10.0, null, 'manual'),
            new PaidLeaveUsageDesignated(self::USER, 'u1', 'wf-1', 'day-1', '2025-05-01', 1.0, 'full', 'pr-1'),
            new PaidLeaveUsageCancelled(self::USER, 'u1', 'user-1', '差戻し'),
        ];

        // 取消後も最後に指定されたusageIdを返す。
        $this->assertSame('u1', $this->queryAfter($cancelled, fn (PaidLeaveAccountAggregate $a) => $a->usageIdForRequestDate('pr-1', '2025-05-01')));

        // 再提出で新しいusageが指定されたら、そちらを返す。
        $resubmitted = array_merge($cancelled, [
            new PaidLeaveUsageDesignated(self::USER, 'u2', 'wf-2', 'day-1', '2025-05-01', 1.0, 'full', 'pr-1'),
        ]);
        $this->assertSame('u2', $this->queryAfter($resubmitted, fn (PaidLeaveAccountAggregate $a) => $a->usageIdForRequestDate('pr-1', '2025-05-01')));
    }

    public function test_usage_ids_for_request_lists_each_day_of_a_period_request_in_date_order(): void
    {
        $events = [
            new PaidLeaveGrantCreated(self::USER, 'g1', '2025-04-01', '2027-04-01', 10.0, null, 'manual'),
            new PaidLeaveUsageDesignated(self::USER, 'u2', 'wf-1', null, '2025-05-03', 1.0, 'full', 'pr-1'),
            new PaidLeaveUsageDesignated(self::USER, 'u1', 'wf-1', null, '2025-05-01', 1.0, 'full', 'pr-1'),
            new PaidLeaveUsageDesignated(self::USER, 'u9', 'wf-9', null, '2025-05-01', 1.0, 'full', 'pr-other'),
        ];

        $this->assertSame(['u1', 'u2'], $this->queryAfter($events, fn (PaidLeaveAccountAggregate $a) => $a->usageIdsForRequest('pr-1')));
        $this->assertSame('u2', $this->queryAfter($events, fn (PaidLeaveAccountAggregate $a) => $a->usageIdForRequestDate('pr-1', '2025-05-03')));
        $this->assertNull($this->queryAfter($events, fn (PaidLeaveAccountAggregate $a) => $a->usageIdForRequestDate('pr-1', '2025-05-02')));
        $this->assertSame([], $this->queryAfter($events, fn (PaidLeaveAccountAggregate $a) => $a->usageIdsForRequest('pr-unknown')));
    }

    public function test_has_active_usage_for_request_date_is_decided_per_day(): void
    {
        $events = [
            new PaidLeaveGrantCreated(self::USER, 'g1', '2025-04-01', '2027-04-01', 10.0, null, 'manual'),
            new PaidLeaveUsageDesignated(self::USER, 'u1', 'wf-1', null, '2025-05-01', 1.0, 'full', 'pr-1'),
            new PaidLeaveUsageDesignated(self::USER, 'u2', 'wf-1', null, '2025-05-02', 1.0, 'full', 'pr-1'),
            new PaidLeaveUsageCancelled(self::USER, 'u1', 'user-1', null),
        ];

        $this->assertFalse($this->queryAfter($events, fn (PaidLeaveAccountAggregate $a) => $a->hasActiveUsageForRequestDate('pr-1', '2025-05-01')));
        $this->assertTrue($this->queryAfter($events, fn (PaidLeaveAccountAggregate $a) => $a->hasActiveUsageForRequestDate('pr-1', '2025-05-02')));
        $this->assertFalse($this->queryAfter($events, fn (PaidLeaveAccountAggregate $a) => $a->hasActiveUsageForRequestDate('pr-1', '2025-05-03')));
    }

    public function test_usage_status_reports_designated_confirmed_cancelled_and_null(): void
    {
        $grant = new PaidLeaveGrantCreated(self::USER, 'g1', '2025-04-01', '2027-04-01', 10.0, null, 'manual');
        $designated = new PaidLeaveUsageDesignated(self::USER, 'u1', 'wf-1', 'day-1', '2025-05-01', 1.0, 'full', 'pr-1');

        $this->assertSame('designated', $this->queryAfter([$grant, $designated], fn (PaidLeaveAccountAggregate $a) => $a->usageStatus('u1')));
        $this->assertSame('confirmed', $this->queryAfter([$grant, $designated, new PaidLeaveUsageConfirmed(self::USER, 'u1', 'approver-1')], fn (PaidLeaveAccountAggregate $a) => $a->usageStatus('u1')));
        $this->assertSame('cancelled', $this->queryAfter([$grant, $designated, new PaidLeaveUsageCancelled(self::USER, 'u1', 'user-1', null)], fn (PaidLeaveAccountAggregate $a) => $a->usageStatus('u1')));
        $this->assertNull($this->queryAfter([$grant], fn (PaidLeaveAccountAggregate $a) => $a->usageStatus('u-unknown')));
    }

    public function test_has_active_usage_for_request_is_false_after_cancel_and_true_after_redesignation(): void
    {
        $grant = new PaidLeaveGrantCreated(self::USER, 'g1', '2025-04-01', '2027-04-01', 10.0, null, 'manual');
        $designated = new PaidLeaveUsageDesignated(self::USER, 'u1', 'wf-1', 'day-1', '2025-05-01', 1.0, 'full', 'pr-1');
        $cancelled = new PaidLeaveUsageCancelled(self::USER, 'u1', 'user-1', '差戻し');

        $this->assertFalse($this->queryAfter([$grant], fn (PaidLeaveAccountAggregate $a) => $a->hasActiveUsageForRequest('pr-1')));
        $this->assertTrue($this->queryAfter([$grant, $designated], fn (PaidLeaveAccountAggregate $a) => $a->hasActiveUsageForRequest('pr-1')));
        $this->assertFalse($this->queryAfter([$grant, $designated, $cancelled], fn (PaidLeaveAccountAggregate $a) => $a->hasActiveUsageForRequest('pr-1')));
        $this->assertTrue($this->queryAfter(
            [$grant, $designated, $cancelled, new PaidLeaveUsageDesignated(self::USER, 'u2', 'wf-2', 'day-1', '2025-05-01', 1.0, 'full', 'pr-1')],
            fn (PaidLeaveAccountAggregate $a) => $a->hasActiveUsageForRequest('pr-1'),
        ));
    }

    // ---- Usage: 承認時の充当(残数が足りる場合・将来付与で補う場合。論点17改訂) ----

    public function test_confirm_succeeds_when_balance_exactly_covers_usage(): void
    {
        PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->given([
                new PaidLeaveGrantCreated(self::USER, 'g1', '2025-04-01', '2027-04-01', 3.0, null, 'manual'),
                new PaidLeaveUsageDesignated(self::USER, 'u1', 'wf-1', 'day-1', '2025-05-01', 3.0),
            ])
            ->when(function (PaidLeaveAccountAggregate $aggregate) {
                $aggregate->confirmUsage('u1', 'approver-1');
            })
            ->assertRecorded([
                new PaidLeaveUsageConfirmed(self::USER, 'u1', 'approver-1'),
                new PaidLeaveUsageAllocated(self::USER, 'u1', 'g1', 3.0),
            ]);
    }

    public function test_confirm_succeeds_when_nearest_future_grant_covers_the_shortfall(): void
    {
        PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->given([
                new PaidLeaveGrantCreated(self::USER, 'g1', '2025-04-01', '2027-04-01', 1.0, null, 'manual'),
                new PaidLeaveGrantCreated(self::USER, 'g2', '2025-07-01', '2027-07-01', 2.0, null, 'manual'),
                new PaidLeaveUsageDesignated(self::USER, 'u1', 'wf-1', 'day-1', '2025-05-01', 3.0),
            ])
            ->when(function (PaidLeaveAccountAggregate $aggregate) {
                $aggregate->confirmUsage('u1', 'approver-1');
            })
            ->assertRecorded([
                new PaidLeaveUsageConfirmed(self::USER, 'u1', 'approver-1'),
                new PaidLeaveUsageAllocated(self::USER, 'u1', 'g1', 1.0),
                new PaidLeaveUsageAllocated(self::USER, 'u1', 'g2', 2.0),
            ]);
    }

    public function test_confirm_allocates_the_available_part_from_nearest_future_grant_and_leaves_remainder_unallocated(): void
    {
        // 論点17改訂: 将来付与(g2)でも不足を補えない分は拒否せず未充当のまま残す(g1 1.0 + g2 1.0、残り1.0は未充当)。
        PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->given([
                new PaidLeaveGrantCreated(self::USER, 'g1', '2025-04-01', '2027-04-01', 1.0, null, 'manual'),
                new PaidLeaveGrantCreated(self::USER, 'g2', '2025-07-01', '2027-07-01', 1.0, null, 'manual'),
                new PaidLeaveUsageDesignated(self::USER, 'u1', 'wf-1', 'day-1', '2025-05-01', 3.0),
            ])
            ->when(function (PaidLeaveAccountAggregate $aggregate) {
                $aggregate->confirmUsage('u1', 'approver-1');
            })
            ->assertRecorded([
                new PaidLeaveUsageConfirmed(self::USER, 'u1', 'approver-1'),
                new PaidLeaveUsageAllocated(self::USER, 'u1', 'g1', 1.0),
                new PaidLeaveUsageAllocated(self::USER, 'u1', 'g2', 1.0),
            ]);
    }

    public function test_confirm_accepts_float_rounding_difference_as_exact_balance(): void
    {
        PaidLeaveAccountAggregate::fake(self::USER)->forUser(self::USER)
            ->given([
                new PaidLeaveGrantCreated(self::USER, 'g1', '2025-04-01', '2026-04-01', 0.1, null, 'manual'),
                new PaidLeaveGrantCreated(self::USER, 'g2', '2025-04-02', '2027-04-01', 0.2, null, 'manual'),
                new PaidLeaveUsageDesignated(self::USER, 'u1', 'wf-1', 'day-1', '2025-05-01', 0.3),
            ])
            ->when(function (PaidLeaveAccountAggregate $aggregate) {
                $aggregate->confirmUsage('u1', 'approver-1');
            })
            ->assertRecorded([
                new PaidLeaveUsageConfirmed(self::USER, 'u1', 'approver-1'),
                new PaidLeaveUsageAllocated(self::USER, 'u1', 'g1', 0.1),
                new PaidLeaveUsageAllocated(self::USER, 'u1', 'g2', 0.19999999999999998),
            ]);
    }
}
