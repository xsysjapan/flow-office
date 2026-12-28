<?php

namespace Tests\Unit\Integration;

use App\Domain\EventSourcing\Exceptions\DomainRuleException;
use App\Domain\Integration\Aggregates\OAuthAutoTrustRuleAggregate;
use App\Domain\Integration\Support\OAuthRedirectUrl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 自動信頼ルールの集約の業務ルール(docs/changesets/20261227-oauth-client-trust 仕様確定事項B.5)。
 */
class OAuthAutoTrustRuleAggregateTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://agent.meta.ai/api/hatch/oauth/callback';

    private function id(): string
    {
        return OAuthRedirectUrl::ruleId(self::URL);
    }

    private function eventCount(string $eventClass): int
    {
        return DB::table('stored_events')->where('event_class', $eventClass)->where('aggregate_uuid', $this->id())->count();
    }

    private function payload(string $eventClass): array
    {
        return json_decode(DB::table('stored_events')->where('event_class', $eventClass)->where('aggregate_uuid', $this->id())->orderByDesc('id')->value('event_properties'), true);
    }

    public function test_an_admin_registration_records_the_source_and_the_initial_state(): void
    {
        OAuthAutoTrustRuleAggregate::retrieve($this->id())->register(self::URL, 'Muse', true, 'reuse', 'u-1', '管理 花子')->persist();

        $payload = $this->payload('oauth_auto_trust_rule.registered');
        $this->assertSame('admin', $payload['source']);
        $this->assertTrue($payload['initialTrusted']);
        $this->assertSame('reuse', $payload['initialRefreshTokenPolicy']);
        $this->assertSame('管理 花子', $payload['createdByUserName']);
        $this->assertNull($payload['firstClientId']);
    }

    public function test_registering_an_existing_rule_is_refused_even_when_it_was_auto_created(): void
    {
        OAuthAutoTrustRuleAggregate::retrieve($this->id())->registerIfAbsent(self::URL, 'Muse', 'client-1')->persist();

        $this->expectException(DomainRuleException::class);
        OAuthAutoTrustRuleAggregate::retrieve($this->id())->register(self::URL, 'Muse', true, 'rotate', 'u-1', '管理');
    }

    public function test_auto_creation_is_untrusted_rotate_without_creator_and_is_idempotent(): void
    {
        OAuthAutoTrustRuleAggregate::retrieve($this->id())->registerIfAbsent(self::URL, 'Muse', 'client-1')->persist();
        OAuthAutoTrustRuleAggregate::retrieve($this->id())->registerIfAbsent(self::URL, 'Other', 'client-2')->persist();

        $this->assertSame(1, $this->eventCount('oauth_auto_trust_rule.registered'));
        $payload = $this->payload('oauth_auto_trust_rule.registered');
        $this->assertSame('auto', $payload['source']);
        $this->assertFalse($payload['initialTrusted']);
        $this->assertSame('rotate', $payload['initialRefreshTokenPolicy']);
        $this->assertNull($payload['createdByUserId']);
        $this->assertSame('client-1', $payload['firstClientId']);
        $this->assertSame('Muse', $payload['label']);
    }

    public function test_changing_the_initial_state_records_previous_and_skips_the_same_state(): void
    {
        OAuthAutoTrustRuleAggregate::retrieve($this->id())->registerIfAbsent(self::URL, 'Muse', 'client-1')->persist();

        OAuthAutoTrustRuleAggregate::retrieve($this->id())->changeInitialState(false, 'rotate', 'u-1', '管理')->persist();
        $this->assertSame(0, $this->eventCount('oauth_auto_trust_rule.initial_state_changed'));

        OAuthAutoTrustRuleAggregate::retrieve($this->id())->changeInitialState(true, 'reuse', 'u-1', '管理')->persist();
        $payload = $this->payload('oauth_auto_trust_rule.initial_state_changed');
        $this->assertFalse($payload['previousInitialTrusted']);
        $this->assertSame('rotate', $payload['previousInitialRefreshTokenPolicy']);
        $this->assertTrue($payload['initialTrusted']);
        $this->assertSame('reuse', $payload['initialRefreshTokenPolicy']);
    }

    public function test_changing_or_deleting_a_missing_rule_is_refused_and_a_deleted_url_can_be_registered_again(): void
    {
        $missing = fn () => OAuthAutoTrustRuleAggregate::retrieve($this->id());
        try {
            $missing()->changeInitialState(true, 'rotate', 'u-1', '管理');
            $this->fail('未登録のルールは変更できない');
        } catch (DomainRuleException) {
            $this->assertTrue(true);
        }
        try {
            $missing()->delete('u-1', '管理');
            $this->fail('未登録のルールは削除できない');
        } catch (DomainRuleException) {
            $this->assertTrue(true);
        }

        OAuthAutoTrustRuleAggregate::retrieve($this->id())->registerIfAbsent(self::URL, 'Muse', 'client-1')->persist();
        OAuthAutoTrustRuleAggregate::retrieve($this->id())->delete('u-1', '管理')->persist();
        $this->assertSame(self::URL, $this->payload('oauth_auto_trust_rule.deleted')['redirectUrl']);

        OAuthAutoTrustRuleAggregate::retrieve($this->id())->register(self::URL, 'Muse', true, 'rotate', 'u-1', '管理')->persist();
        $this->assertTrue(OAuthAutoTrustRuleAggregate::retrieve($this->id())->exists());
    }
}
