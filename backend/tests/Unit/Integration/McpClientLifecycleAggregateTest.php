<?php

namespace Tests\Unit\Integration;

use App\Domain\EventSourcing\Exceptions\DomainRuleException;
use App\Domain\Integration\Aggregates\McpClientTrustAggregate;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * OAuth2クライアントの登録・変更・削除の業務ルール(McpClientTrustAggregate。docs/changesets/20261224-admin-oauth-client-management 決定9・R13)。
 * 削除後の認定・変更はDomainRuleException。削除の2回目は何も記録しない。名前は分かっている最後の名前。
 */
class McpClientLifecycleAggregateTest extends TestCase
{
    use RefreshDatabase;

    private const ID = 'client-life-1';

    /** 削除・認定の連鎖(Reactor)が操作者を引くため、実在する管理者を作る(認定の権限を持つ)。 */
    private string $adminId;

    protected function setUp(): void
    {
        parent::setUp();

        $admin = User::factory()->create();
        $this->assignRole($admin, Role::query()->firstOrCreate(['code' => Role::ADMIN], ['name' => 'Admin']));
        $this->adminId = $admin->id;
    }

    private function eventCount(string $eventClass): int
    {
        return DB::table('stored_events')->where('event_class', $eventClass)->count();
    }

    private function register(bool $certify = false): void
    {
        McpClientTrustAggregate::retrieve(self::ID)
            ->register('Claude', ['https://claude.ai/cb'], false, $certify, $this->adminId, '2026-12-24 10:00:00')
            ->persist();
    }

    public function test_registering_records_the_event_with_the_fields_and_no_secret(): void
    {
        $this->register(certify: true);

        $row = DB::table('stored_events')->where('event_class', 'mcp_client.registered')->first();
        $payload = json_decode($row->event_properties, true);
        $this->assertSame(self::ID, $payload['clientId']);
        $this->assertSame('Claude', $payload['clientName']);
        $this->assertSame(['https://claude.ai/cb'], $payload['redirectUris']);
        $this->assertFalse($payload['isConfidential']);
        $this->assertTrue($payload['certify']);
        $this->assertSame($this->adminId, $payload['registeredByUserId']);
        $this->assertSame('2026-12-24 10:00:00', $payload['registeredAt']);
        $this->assertArrayNotHasKey('clientSecret', $payload);
        $this->assertArrayNotHasKey('client_secret', $payload);
    }

    public function test_registering_the_same_live_client_twice_is_rejected(): void
    {
        $this->register();

        $this->expectException(DomainRuleException::class);
        $this->register();
    }

    public function test_update_after_delete_is_rejected(): void
    {
        $this->register();
        McpClientTrustAggregate::retrieve(self::ID)->delete($this->adminId)->persist();

        $this->expectException(DomainRuleException::class);
        McpClientTrustAggregate::retrieve(self::ID)->update('New', ['https://claude.ai/cb'], $this->adminId)->persist();
    }

    public function test_trust_after_delete_is_rejected(): void
    {
        $this->register();
        McpClientTrustAggregate::retrieve(self::ID)->delete($this->adminId)->persist();

        $this->expectException(DomainRuleException::class);
        McpClientTrustAggregate::retrieve(self::ID)->trust('Claude', 'claude.ai', $this->adminId, 'Admin')->persist();
    }

    public function test_deleting_twice_records_one_deleted_event(): void
    {
        $this->register();
        McpClientTrustAggregate::retrieve(self::ID)->delete($this->adminId)->persist();
        McpClientTrustAggregate::retrieve(self::ID)->delete($this->adminId)->persist();

        $this->assertSame(1, $this->eventCount('mcp_client.deleted'));
    }

    public function test_the_deleted_event_carries_the_last_known_name_and_empty_when_unknown(): void
    {
        $this->register();
        McpClientTrustAggregate::retrieve(self::ID)->update('Renamed', ['https://claude.ai/cb'], $this->adminId)->persist();
        McpClientTrustAggregate::retrieve(self::ID)->delete($this->adminId)->persist();

        $payload = json_decode(DB::table('stored_events')->where('event_class', 'mcp_client.deleted')->value('event_properties'), true);
        $this->assertSame('Renamed', $payload['clientName']);

        // 登録の記録が無い(CLIで作られた等)クライアントの削除は名前を空文字にする。
        McpClientTrustAggregate::retrieve('client-unknown')->delete($this->adminId)->persist();
        $unknown = json_decode(DB::table('stored_events')->where('aggregate_uuid', 'client-unknown')->value('event_properties'), true);
        $this->assertSame('', $unknown['clientName']);
    }

    public function test_untrust_keeps_the_trusted_name_even_after_an_update(): void
    {
        $this->register();
        McpClientTrustAggregate::retrieve(self::ID)->trust('Claude', 'claude.ai', $this->adminId, 'Admin')->persist();
        McpClientTrustAggregate::retrieve(self::ID)->update('Renamed', ['https://claude.ai/cb'], $this->adminId)->persist();
        McpClientTrustAggregate::retrieve(self::ID)->untrust($this->adminId, 'Admin')->persist();

        $payload = json_decode(DB::table('stored_events')->where('event_class', 'mcp_client.untrusted')->value('event_properties'), true);
        $this->assertSame('Claude', $payload['clientName']);
    }
}
