<?php

namespace Tests\Unit\Integration;

use App\Domain\EventSourcing\Exceptions\DomainRuleException;
use App\Domain\Integration\Aggregates\McpClientTrustAggregate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * McpClientTrustAggregate の冪等性と、解除イベントが認定時の名前・接続先を引き継ぐこと(docs/changesets/20261220-trusted-mcp-clients 決定8)。
 */
class McpClientTrustAggregateTest extends TestCase
{
    use RefreshDatabase;

    private function eventCount(string $eventClass): int
    {
        return DB::table('stored_events')->where('event_class', $eventClass)->count();
    }

    public function test_trusting_twice_records_one_trusted_event(): void
    {
        McpClientTrustAggregate::retrieve('client-1')->trust('Claude', 'claude.ai', 'user-a', 'Admin A')->persist();
        McpClientTrustAggregate::retrieve('client-1')->trust('Claude', 'claude.ai', 'user-b', 'Admin B')->persist();

        $this->assertSame(1, $this->eventCount('mcp_client.trusted'));
        $event = DB::table('stored_events')->where('event_class', 'mcp_client.trusted')->first();
        $payload = json_decode($event->event_properties, true);
        $this->assertSame('client-1', $payload['clientId']);
        $this->assertSame('Claude', $payload['clientName']);
        $this->assertSame('claude.ai', $payload['redirectHost']);
        $this->assertSame('user-a', $payload['trustedByUserId']);
        $this->assertSame('Admin A', $payload['trustedByUserName']);
    }

    public function test_untrusting_a_client_that_is_not_certified_records_nothing(): void
    {
        McpClientTrustAggregate::retrieve('client-1')->untrust('user-a', 'Admin A')->persist();

        $this->assertSame(0, $this->eventCount('mcp_client.untrusted'));
        $this->assertSame(0, $this->eventCount('mcp_client.trusted'));
    }

    public function test_untrusting_twice_records_one_untrusted_event_that_carries_the_certified_name_and_host(): void
    {
        McpClientTrustAggregate::retrieve('client-1')->trust('Claude', 'claude.ai', 'user-a', 'Admin A')->persist();
        McpClientTrustAggregate::retrieve('client-1')->untrust('user-b', 'Admin B')->persist();
        McpClientTrustAggregate::retrieve('client-1')->untrust('user-b', 'Admin B')->persist();

        $this->assertSame(1, $this->eventCount('mcp_client.untrusted'));
        $payload = json_decode(DB::table('stored_events')->where('event_class', 'mcp_client.untrusted')->value('event_properties'), true);
        $this->assertSame('client-1', $payload['clientId']);
        $this->assertSame('Claude', $payload['clientName']);
        $this->assertSame('claude.ai', $payload['redirectHost']);
        $this->assertSame('user-b', $payload['untrustedByUserId']);
        $this->assertSame('Admin B', $payload['untrustedByUserName']);
    }

    public function test_certifying_again_after_removal_records_a_new_trusted_event(): void
    {
        McpClientTrustAggregate::retrieve('client-1')->trust('Claude', 'claude.ai', 'user-a', 'Admin A')->persist();
        McpClientTrustAggregate::retrieve('client-1')->untrust('user-a', 'Admin A')->persist();
        McpClientTrustAggregate::retrieve('client-1')->trust('Claude', 'claude.ai', 'user-a', 'Admin A')->persist();

        $this->assertSame(2, $this->eventCount('mcp_client.trusted'));
        $this->assertSame(1, $this->eventCount('mcp_client.untrusted'));
    }

    public function test_requesting_for_a_certified_client_is_refused(): void
    {
        McpClientTrustAggregate::retrieve('client-1')->trust('Claude', 'claude.ai', 'user-a', 'Admin A')->persist();

        $this->expectException(DomainRuleException::class);
        McpClientTrustAggregate::retrieve('client-1')->requestTrust('Claude', 'claude.ai', 'employee-a', 'admin-b', '勤怠の打刻');
    }
}
