<?php

namespace Tests\Unit\Integration;

use App\Domain\EventSourcing\Exceptions\DomainRuleException;
use App\Domain\Integration\Aggregates\OAuthClientAggregate;
use App\Domain\Integration\Support\OAuthClientTrustBasis;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * OAuth2クライアントの集約の業務ルール(docs/changesets/20261227-oauth-client-trust 仕様確定事項A)。
 * 記録・信頼・解除・ブロック・リフレッシュトークンは、同じ状態への変更は何も記録しない(冪等)。削除後の操作は DomainRuleException。
 * 登録・変更・削除の保守(docs/changesets/20261224-admin-oauth-client-management 決定9・R13)も同じ集約。
 */
class OAuthClientAggregateTest extends TestCase
{
    use RefreshDatabase;

    private const ID = 'client-agg-1';

    private function eventCount(string $eventClass, string $id = self::ID): int
    {
        return DB::table('stored_events')->where('event_class', $eventClass)->where('aggregate_uuid', $id)->count();
    }

    private function payload(string $eventClass, string $id = self::ID): array
    {
        return json_decode(DB::table('stored_events')->where('event_class', $eventClass)->where('aggregate_uuid', $id)->orderByDesc('id')->value('event_properties'), true);
    }

    private function record(bool $trusted = false, string $basis = OAuthClientTrustBasis::NONE, string $policy = 'rotate', string $id = self::ID): OAuthClientAggregate
    {
        return OAuthClientAggregate::retrieve($id)
            ->record('Muse', ['https://agent.meta.ai/cb'], $trusted, $basis, [], [], $policy);
    }

    public function test_recording_keeps_the_initial_state_and_a_second_record_is_a_no_op(): void
    {
        $this->record(true, OAuthClientTrustBasis::RULE, 'reuse')->persist();
        $this->record(false, OAuthClientTrustBasis::NONE, 'rotate')->persist();

        $this->assertSame(1, $this->eventCount('oauth_client.recorded'));
        $payload = $this->payload('oauth_client.recorded');
        $this->assertTrue($payload['trusted']);
        $this->assertSame('rule', $payload['trustBasis']);
        $this->assertSame('reuse', $payload['refreshTokenPolicy']);
        $aggregate = OAuthClientAggregate::retrieve(self::ID);
        $this->assertTrue($aggregate->isRecorded());
        $this->assertTrue($aggregate->isTrusted());
        $this->assertSame('reuse', $aggregate->refreshTokenPolicy());
    }

    public function test_trust_and_untrust_are_idempotent_and_record_the_actor(): void
    {
        $this->record()->persist();

        OAuthClientAggregate::retrieve(self::ID)->trust('u-1', '太郎')->persist();
        OAuthClientAggregate::retrieve(self::ID)->trust('u-2', '次郎')->persist();
        $this->assertSame(1, $this->eventCount('oauth_client.trusted'));
        $this->assertSame('manual', $this->payload('oauth_client.trusted')['trustBasis']);
        $this->assertSame('太郎', $this->payload('oauth_client.trusted')['changedByUserName']);

        OAuthClientAggregate::retrieve(self::ID)->untrust('u-2', '次郎')->persist();
        OAuthClientAggregate::retrieve(self::ID)->untrust('u-2', '次郎')->persist();
        $this->assertSame(1, $this->eventCount('oauth_client.untrusted'));
        $this->assertFalse(OAuthClientAggregate::retrieve(self::ID)->isTrusted());
    }

    public function test_untrusting_an_untrusted_client_records_nothing(): void
    {
        $this->record()->persist();
        OAuthClientAggregate::retrieve(self::ID)->untrust('u-1', '太郎')->persist();

        $this->assertSame(0, $this->eventCount('oauth_client.untrusted'));
    }

    public function test_block_is_independent_of_trust_and_idempotent(): void
    {
        $this->record(true, OAuthClientTrustBasis::RULE)->persist();

        OAuthClientAggregate::retrieve(self::ID)->block('u-1', '管理', '不審')->persist();
        OAuthClientAggregate::retrieve(self::ID)->block('u-1', '管理')->persist();
        $this->assertSame(1, $this->eventCount('oauth_client.blocked'));
        $this->assertSame('不審', $this->payload('oauth_client.blocked')['note']);

        // 信頼を解除してもブロックは外れず、ブロックしても信頼は変わらない。
        OAuthClientAggregate::retrieve(self::ID)->untrust('u-2', '一般')->persist();
        $aggregate = OAuthClientAggregate::retrieve(self::ID);
        $this->assertTrue($aggregate->isBlocked());
        $this->assertFalse($aggregate->isTrusted());

        OAuthClientAggregate::retrieve(self::ID)->unblock('u-1', '管理')->persist();
        OAuthClientAggregate::retrieve(self::ID)->unblock('u-1', '管理')->persist();
        $this->assertSame(1, $this->eventCount('oauth_client.unblocked'));
        $this->assertFalse(OAuthClientAggregate::retrieve(self::ID)->isBlocked());
    }

    public function test_changing_the_refresh_policy_records_previous_and_current_and_skips_the_same_value(): void
    {
        $this->record()->persist();

        OAuthClientAggregate::retrieve(self::ID)->changeRefreshTokenPolicy('rotate', 'u-1', '太郎')->persist();
        $this->assertSame(0, $this->eventCount('oauth_client.refresh_policy_changed'));

        OAuthClientAggregate::retrieve(self::ID)->changeRefreshTokenPolicy('reuse', 'u-1', '太郎')->persist();
        $payload = $this->payload('oauth_client.refresh_policy_changed');
        $this->assertSame('rotate', $payload['previousRefreshTokenPolicy']);
        $this->assertSame('reuse', $payload['refreshTokenPolicy']);
        $this->assertSame('reuse', OAuthClientAggregate::retrieve(self::ID)->refreshTokenPolicy());
    }

    public function test_an_invalid_refresh_policy_is_refused(): void
    {
        $this->record()->persist();

        $this->expectException(DomainRuleException::class);
        OAuthClientAggregate::retrieve(self::ID)->changeRefreshTokenPolicy('keep', 'u-1', '太郎');
    }

    public function test_registering_records_the_event_with_the_fields_and_no_secret(): void
    {
        OAuthClientAggregate::retrieve(self::ID)
            ->register('Claude', ['https://claude.ai/cb'], false, true, 'reuse', 'u-1', '管理 花子', '2026-12-24 10:00:00')
            ->persist();

        $payload = $this->payload('oauth_client.registered');
        $this->assertSame(self::ID, $payload['clientId']);
        $this->assertSame(['https://claude.ai/cb'], $payload['redirectUris']);
        $this->assertTrue($payload['trusted']);
        $this->assertSame('reuse', $payload['refreshTokenPolicy']);
        $this->assertSame('管理 花子', $payload['registeredByUserName']);
        $this->assertArrayNotHasKey('clientSecret', $payload);
        $this->assertArrayNotHasKey('client_secret', $payload);
        $aggregate = OAuthClientAggregate::retrieve(self::ID);
        $this->assertTrue($aggregate->isRecorded());
        $this->assertTrue($aggregate->isTrusted());
    }

    public function test_a_registered_client_is_already_recorded_so_recording_does_nothing(): void
    {
        OAuthClientAggregate::retrieve(self::ID)
            ->register('Claude', ['https://claude.ai/cb'], false, false, 'rotate', 'u-1', '管理', '2026-12-24 10:00:00')
            ->persist();
        $this->record(true, OAuthClientTrustBasis::RULE)->persist();

        $this->assertSame(0, $this->eventCount('oauth_client.recorded'));
        $this->assertFalse(OAuthClientAggregate::retrieve(self::ID)->isTrusted());
    }

    public function test_registering_the_same_live_client_twice_is_rejected(): void
    {
        $register = fn () => OAuthClientAggregate::retrieve(self::ID)
            ->register('Claude', ['https://claude.ai/cb'], false, false, 'rotate', 'u-1', '管理', '2026-12-24 10:00:00')
            ->persist();
        $register();

        $this->expectException(DomainRuleException::class);
        $register();
    }

    public function test_every_operation_after_delete_is_rejected(): void
    {
        $this->record()->persist();
        OAuthClientAggregate::retrieve(self::ID)->delete('u-1')->persist();

        $operations = [
            'update' => fn (OAuthClientAggregate $a) => $a->update('New', ['https://x.example.test/cb'], 'u-1'),
            'trust' => fn (OAuthClientAggregate $a) => $a->trust('u-1', '太郎'),
            'untrust' => fn (OAuthClientAggregate $a) => $a->untrust('u-1', '太郎'),
            'block' => fn (OAuthClientAggregate $a) => $a->block('u-1', '太郎'),
            'unblock' => fn (OAuthClientAggregate $a) => $a->unblock('u-1', '太郎'),
            'refresh policy' => fn (OAuthClientAggregate $a) => $a->changeRefreshTokenPolicy('reuse', 'u-1', '太郎'),
            'record' => fn (OAuthClientAggregate $a) => $a->record('Muse', [], false, 'none', [], [], 'rotate'),
        ];

        foreach ($operations as $name => $operation) {
            try {
                $operation(OAuthClientAggregate::retrieve(self::ID));
                $this->fail("{$name} は削除済みのクライアントで拒否される");
            } catch (DomainRuleException) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_deleting_twice_records_one_deleted_event(): void
    {
        $this->record()->persist();
        OAuthClientAggregate::retrieve(self::ID)->delete('u-1')->persist();
        OAuthClientAggregate::retrieve(self::ID)->delete('u-1')->persist();

        $this->assertSame(1, $this->eventCount('oauth_client.deleted'));
    }

    public function test_the_deleted_event_carries_the_last_known_name_and_empty_when_unknown(): void
    {
        $this->record()->persist();
        OAuthClientAggregate::retrieve(self::ID)->update('Renamed', ['https://agent.meta.ai/cb'], 'u-1')->persist();
        OAuthClientAggregate::retrieve(self::ID)->delete('u-1')->persist();
        $this->assertSame('Renamed', $this->payload('oauth_client.deleted')['clientName']);

        // 記録の無い(mcpにだけあった)クライアントの削除は名前を空文字にする。
        OAuthClientAggregate::retrieve('client-unknown')->delete('u-1')->persist();
        $this->assertSame('', $this->payload('oauth_client.deleted', 'client-unknown')['clientName']);
    }
}
