<?php

namespace Tests\Unit\Integration;

use App\Domain\EventSourcing\Exceptions\DomainRuleException;
use App\Domain\Integration\Aggregates\ApplicationIntegrationAggregate;
use App\Domain\Integration\Support\IntegrationRevocationReason;
use App\Models\IntegrationClientType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * 連携の無効化・有効化・削除(Aggregate)の業務ルール(changeset 20261224-integration-disable-enable-delete 決定3)。
 * 有効 ⇄ 無効は元に戻せる。削除(revoke)は有効・無効のどちらからでもできる。削除済みへの無効化・有効化は拒否する。
 * 同じ状態への操作は何も記録しない(冪等)。
 */
class ApplicationIntegrationDisableEnableTest extends TestCase
{
    use RefreshDatabase;

    /**
     * 有効な連携を1つ登録して、そのIDを返す。
     */
    private function registeredIntegration(User $owner): string
    {
        $uuid = (string) Str::uuid();
        ApplicationIntegrationAggregate::retrieve($uuid)->register(
            ownerType: 'personal',
            ownerUserId: $owner->id,
            clientType: IntegrationClientType::API_CLIENT,
            clientName: 'API',
            purpose: null,
            personalAccessTokenId: $owner->createToken('連携')->accessToken->id,
            scopes: [],
            registeredByUserId: $owner->id,
        )->persist();

        return $uuid;
    }

    private function eventCount(string $eventClass): int
    {
        return DB::table('stored_events')->where('event_class', $eventClass)->count();
    }

    public function test_disabling_then_enabling_returns_the_integration_to_active(): void
    {
        $owner = User::factory()->create();
        $uuid = $this->registeredIntegration($owner);

        ApplicationIntegrationAggregate::retrieve($uuid)->disable($owner->id, '2026-12-24 10:00:00')->persist();
        $this->assertSame('disabled', ApplicationIntegrationAggregate::retrieve($uuid)->status());

        ApplicationIntegrationAggregate::retrieve($uuid)->enable($owner->id, '2026-12-24 11:00:00')->persist();
        $this->assertSame('active', ApplicationIntegrationAggregate::retrieve($uuid)->status());

        $this->assertSame(1, $this->eventCount('application_integration.disabled'));
        $this->assertSame(1, $this->eventCount('application_integration.enabled'));
    }

    public function test_disabling_an_already_disabled_integration_records_nothing(): void
    {
        $owner = User::factory()->create();
        $uuid = $this->registeredIntegration($owner);
        ApplicationIntegrationAggregate::retrieve($uuid)->disable($owner->id, '2026-12-24 10:00:00')->persist();

        $again = ApplicationIntegrationAggregate::retrieve($uuid)->disable($owner->id, '2026-12-24 10:30:00');

        $this->assertSame([], $again->getRecordedEvents());
        $again->persist();
        $this->assertSame(1, $this->eventCount('application_integration.disabled'));
    }

    public function test_enabling_an_active_integration_records_nothing(): void
    {
        $owner = User::factory()->create();
        $uuid = $this->registeredIntegration($owner);

        $again = ApplicationIntegrationAggregate::retrieve($uuid)->enable($owner->id, '2026-12-24 10:00:00');

        $this->assertSame([], $again->getRecordedEvents());
        $again->persist();
        $this->assertSame(0, $this->eventCount('application_integration.enabled'));
        $this->assertSame('active', ApplicationIntegrationAggregate::retrieve($uuid)->status());
    }

    public function test_a_disabled_integration_can_be_deleted_as_revoked_with_the_reason(): void
    {
        $owner = User::factory()->create();
        $uuid = $this->registeredIntegration($owner);
        ApplicationIntegrationAggregate::retrieve($uuid)->disable($owner->id, '2026-12-24 10:00:00')->persist();

        ApplicationIntegrationAggregate::retrieve($uuid)->revoke($owner->id, IntegrationRevocationReason::USER)->persist();

        $restored = ApplicationIntegrationAggregate::retrieve($uuid);
        $this->assertSame('revoked', $restored->status());
        $this->assertSame(IntegrationRevocationReason::USER, $restored->revokedReason());
    }

    public function test_disabling_a_revoked_integration_is_rejected_without_recording(): void
    {
        $owner = User::factory()->create();
        $uuid = $this->registeredIntegration($owner);
        ApplicationIntegrationAggregate::retrieve($uuid)->revoke($owner->id, IntegrationRevocationReason::USER)->persist();

        $this->expectException(DomainRuleException::class);
        try {
            ApplicationIntegrationAggregate::retrieve($uuid)->disable($owner->id, '2026-12-24 10:00:00');
        } finally {
            $this->assertSame(0, $this->eventCount('application_integration.disabled'));
            $this->assertSame('revoked', ApplicationIntegrationAggregate::retrieve($uuid)->status());
        }
    }

    public function test_enabling_a_revoked_integration_is_rejected_without_recording(): void
    {
        $owner = User::factory()->create();
        $uuid = $this->registeredIntegration($owner);
        ApplicationIntegrationAggregate::retrieve($uuid)->revoke($owner->id, IntegrationRevocationReason::USER)->persist();

        $this->expectException(DomainRuleException::class);
        try {
            ApplicationIntegrationAggregate::retrieve($uuid)->enable($owner->id, '2026-12-24 10:00:00');
        } finally {
            $this->assertSame(0, $this->eventCount('application_integration.enabled'));
            $this->assertSame('revoked', ApplicationIntegrationAggregate::retrieve($uuid)->status());
        }
    }

    public function test_revoking_an_integration_that_was_never_disabled_still_works(): void
    {
        $owner = User::factory()->create();
        $uuid = $this->registeredIntegration($owner);

        ApplicationIntegrationAggregate::retrieve($uuid)->revoke($owner->id, IntegrationRevocationReason::ADMIN)->persist();

        $this->assertSame('revoked', ApplicationIntegrationAggregate::retrieve($uuid)->status());
        $this->assertSame(0, $this->eventCount('application_integration.disabled'));
    }
}
