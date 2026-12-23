<?php

namespace Tests\Unit\AuthenticationKey;

use App\Domain\AuthenticationKey\Aggregates\AuthenticationKeyAggregate;
use App\Domain\AuthenticationKey\Events\AuthenticationKeyDeleted;
use App\Domain\AuthenticationKey\Events\AuthenticationKeyDisabled;
use App\Domain\AuthenticationKey\Events\AuthenticationKeyEnabled;
use App\Domain\AuthenticationKey\Events\AuthenticationKeyIssued;
use App\Domain\EventSourcing\Exceptions\DomainRuleException;
use Tests\TestCase;

/**
 * 認証キーの状態遷移の業務ルール(changeset 20261224-auth-key-disable-enable-delete 決定2・3)。
 * 無効化・有効化・削除は既に同じ状態なら何も記録せず、削除済みへの操作は DomainRuleException で拒否する。
 */
class AuthenticationKeyAggregateTest extends TestCase
{
    private function issued(): AuthenticationKeyIssued
    {
        return new AuthenticationKeyIssued(
            userId: 'user-1',
            keyType: 'nfc_uid',
            displayName: 'カード',
            keyHash: str_repeat('a', 64),
            validFrom: null,
            validUntil: null,
            metadata: null,
            registeredByUserId: 'user-1',
            registeredAt: '2026-12-24 09:00:00',
        );
    }

    private function disabled(): AuthenticationKeyDisabled
    {
        return new AuthenticationKeyDisabled(disabledByUserId: 'user-1', disabledAt: '2026-12-24 10:00:00');
    }

    private function enabled(): AuthenticationKeyEnabled
    {
        return new AuthenticationKeyEnabled(enabledByUserId: 'user-1', enabledAt: '2026-12-24 11:00:00');
    }

    private function deleted(): AuthenticationKeyDeleted
    {
        return new AuthenticationKeyDeleted(deletedByUserId: 'user-1', deletedAt: '2026-12-24 12:00:00');
    }

    public function test_an_active_key_can_be_disabled(): void
    {
        AuthenticationKeyAggregate::fake()
            ->given([$this->issued()])
            ->when(fn (AuthenticationKeyAggregate $aggregate) => $aggregate->disable('user-2', '2026-12-24 10:00:00'))
            ->assertRecorded([new AuthenticationKeyDisabled('user-2', '2026-12-24 10:00:00')]);
    }

    public function test_a_disabled_key_is_not_disabled_again(): void
    {
        AuthenticationKeyAggregate::fake()
            ->given([$this->issued(), $this->disabled()])
            ->when(fn (AuthenticationKeyAggregate $aggregate) => $aggregate->disable('user-2', '2026-12-24 13:00:00'))
            ->assertNothingRecorded();
    }

    public function test_a_disabled_key_can_be_enabled(): void
    {
        AuthenticationKeyAggregate::fake()
            ->given([$this->issued(), $this->disabled()])
            ->when(fn (AuthenticationKeyAggregate $aggregate) => $aggregate->enable('user-1', '2026-12-24 11:00:00'))
            ->assertRecorded([new AuthenticationKeyEnabled('user-1', '2026-12-24 11:00:00')]);
    }

    public function test_an_active_key_is_not_enabled_again(): void
    {
        AuthenticationKeyAggregate::fake()
            ->given([$this->issued()])
            ->when(fn (AuthenticationKeyAggregate $aggregate) => $aggregate->enable('user-1', '2026-12-24 11:00:00'))
            ->assertNothingRecorded();
    }

    public function test_a_key_disabled_then_enabled_is_active_again_and_can_be_disabled(): void
    {
        AuthenticationKeyAggregate::fake()
            ->given([$this->issued(), $this->disabled(), $this->enabled()])
            ->when(fn (AuthenticationKeyAggregate $aggregate) => $aggregate->disable('user-1', '2026-12-24 13:00:00'))
            ->assertRecorded([new AuthenticationKeyDisabled('user-1', '2026-12-24 13:00:00')]);
    }

    public function test_an_active_or_disabled_key_can_be_deleted(): void
    {
        AuthenticationKeyAggregate::fake()
            ->given([$this->issued()])
            ->when(fn (AuthenticationKeyAggregate $aggregate) => $aggregate->delete('user-1', '2026-12-24 12:00:00'))
            ->assertRecorded([new AuthenticationKeyDeleted('user-1', '2026-12-24 12:00:00')]);

        AuthenticationKeyAggregate::fake()
            ->given([$this->issued(), $this->disabled()])
            ->when(fn (AuthenticationKeyAggregate $aggregate) => $aggregate->delete('user-1', '2026-12-24 12:00:00'))
            ->assertRecorded([new AuthenticationKeyDeleted('user-1', '2026-12-24 12:00:00')]);
    }

    public function test_a_deleted_key_cannot_be_disabled(): void
    {
        $this->expectException(DomainRuleException::class);

        AuthenticationKeyAggregate::fake()
            ->given([$this->issued(), $this->deleted()])
            ->when(fn (AuthenticationKeyAggregate $aggregate) => $aggregate->disable('user-1', '2026-12-24 13:00:00'));
    }

    public function test_a_deleted_key_cannot_be_enabled_even_after_being_disabled(): void
    {
        $this->expectException(DomainRuleException::class);

        AuthenticationKeyAggregate::fake()
            ->given([$this->issued(), $this->disabled(), $this->deleted()])
            ->when(fn (AuthenticationKeyAggregate $aggregate) => $aggregate->enable('user-1', '2026-12-24 13:00:00'));
    }

    public function test_a_deleted_key_cannot_be_deleted_again(): void
    {
        $this->expectException(DomainRuleException::class);

        AuthenticationKeyAggregate::fake()
            ->given([$this->issued(), $this->deleted()])
            ->when(fn (AuthenticationKeyAggregate $aggregate) => $aggregate->delete('user-1', '2026-12-24 13:00:00'));
    }
}
