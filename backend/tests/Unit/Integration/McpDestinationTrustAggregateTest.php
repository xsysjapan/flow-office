<?php

namespace Tests\Unit\Integration;

use App\Domain\EventSourcing\Exceptions\DomainRuleException;
use App\Domain\Integration\Aggregates\McpDestinationTrustAggregate;
use App\Domain\Integration\Support\McpDestinationUri;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 接続先の集約の業務ルール(docs/changesets/20261227-trusted-destination 決定2)。
 * 認定・解除は冪等(記録の数で確かめる)、未認定の更新の扱いの変更は422相当(DomainRuleException)。
 */
class McpDestinationTrustAggregateTest extends TestCase
{
    use RefreshDatabase;

    private const URI = 'https://agent.meta.ai/api/hatch/oauth/callback';

    private function id(): string
    {
        return McpDestinationUri::destinationId(self::URI);
    }

    private function eventCount(string $eventClass): int
    {
        return DB::table('stored_events')->where('event_class', $eventClass)->count();
    }

    private function trust(string $policy = 'rotate', string $label = 'Muse'): void
    {
        McpDestinationTrustAggregate::retrieve($this->id())
            ->trust(self::URI, $label, $policy, 'user-admin', '管理 花子')
            ->persist();
    }

    public function test_trusting_records_one_event_and_the_second_trust_records_nothing_and_keeps_the_settings(): void
    {
        $this->trust('reuse', 'Muse');
        $this->trust('rotate', 'Other');

        $this->assertSame(1, $this->eventCount('mcp_destination.trusted'));
        $payload = json_decode(DB::table('stored_events')->where('event_class', 'mcp_destination.trusted')->value('event_properties'), true);
        $this->assertSame(['destinationId' => $this->id(), 'redirectUri' => self::URI, 'label' => 'Muse', 'refreshTokenPolicy' => 'reuse', 'trustedByUserId' => 'user-admin', 'trustedByUserName' => '管理 花子'], $payload);
    }

    public function test_untrusting_a_destination_that_is_not_trusted_records_nothing(): void
    {
        McpDestinationTrustAggregate::retrieve($this->id())->untrust('user-admin', '管理 花子')->persist();

        $this->assertSame(0, $this->eventCount('mcp_destination.untrusted'));
    }

    public function test_untrusting_records_one_event_and_a_second_untrust_records_nothing(): void
    {
        $this->trust();
        McpDestinationTrustAggregate::retrieve($this->id())->untrust('user-admin', '管理 花子')->persist();
        McpDestinationTrustAggregate::retrieve($this->id())->untrust('user-admin', '管理 花子')->persist();

        $this->assertSame(1, $this->eventCount('mcp_destination.untrusted'));
        $this->assertFalse(McpDestinationTrustAggregate::retrieve($this->id())->isTrusted());
    }

    public function test_trusting_again_after_untrusting_records_a_new_trust(): void
    {
        $this->trust('rotate');
        McpDestinationTrustAggregate::retrieve($this->id())->untrust('user-admin', '管理 花子')->persist();
        $this->trust('reuse');

        $this->assertSame(2, $this->eventCount('mcp_destination.trusted'));
        $this->assertTrue(McpDestinationTrustAggregate::retrieve($this->id())->isTrusted());
    }

    public function test_changing_the_policy_of_an_untrusted_destination_is_refused(): void
    {
        $this->expectException(DomainRuleException::class);

        McpDestinationTrustAggregate::retrieve($this->id())->changeRefreshTokenPolicy('reuse', 'user-admin', '管理 花子');
    }

    public function test_changing_to_the_same_policy_records_nothing_and_a_different_policy_records_one_event(): void
    {
        $this->trust('rotate');

        McpDestinationTrustAggregate::retrieve($this->id())->changeRefreshTokenPolicy('rotate', 'user-admin', '管理 花子')->persist();
        $this->assertSame(0, $this->eventCount('mcp_destination.refresh_policy_changed'));

        McpDestinationTrustAggregate::retrieve($this->id())->changeRefreshTokenPolicy('reuse', 'user-admin', '管理 花子')->persist();
        $this->assertSame(1, $this->eventCount('mcp_destination.refresh_policy_changed'));
        $payload = json_decode(DB::table('stored_events')->where('event_class', 'mcp_destination.refresh_policy_changed')->value('event_properties'), true);
        $this->assertSame('rotate', $payload['previousRefreshTokenPolicy']);
        $this->assertSame('reuse', $payload['refreshTokenPolicy']);
    }

    public function test_a_policy_other_than_rotate_or_reuse_is_refused(): void
    {
        $this->expectException(DomainRuleException::class);

        McpDestinationTrustAggregate::retrieve($this->id())->trust(self::URI, 'Muse', 'never', 'user-admin', '管理 花子');
    }
}
