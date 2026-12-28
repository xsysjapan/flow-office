<?php

namespace Tests\Unit\Integration;

use App\Domain\Integration\Migration\OAuthClientTrustHistoryBuilder;
use App\Domain\Integration\Migration\PlannedEvent;
use Tests\TestCase;

/**
 * 旧イベントの生の行から新しいイベント構成の計画を作る規則(DBを使わない。変更セット 20261227-oauth-client-trust 仕様確定事項F.16〜F.18)。
 */
class OAuthClientTrustHistoryBuilderTest extends TestCase
{
    private function row(int $id, string $class, string $uuid, array $props, string $at = '2026-12-01 00:00:00'): array
    {
        return ['id' => $id, 'aggregate_uuid' => $uuid, 'event_class' => $class, 'properties' => $props, 'created_at' => $at, 'meta_created_at' => $at];
    }

    /** @return list<string> */
    private function classes(array $events, string $uuid): array
    {
        return array_values(array_map(
            fn (PlannedEvent $e) => class_basename($e->event),
            array_filter($events, fn (PlannedEvent $e) => $e->aggregateUuid === $uuid),
        ));
    }

    public function test_admin_registered_client_trust_event_following_registration_is_not_duplicated(): void
    {
        $registered = $this->row(1, 'mcp_client.registered', 'c1', ['clientId' => 'c1', 'clientName' => 'A', 'redirectUris' => ['https://a.example/cb'], 'isConfidential' => false, 'certify' => true, 'registeredByUserId' => 'u1', 'registeredAt' => 'x']);
        $trusted = $this->row(2, 'mcp_client.trusted', 'c1', ['clientId' => 'c1', 'trustedByUserId' => 'u1', 'trustedByUserName' => 'N']);
        $mcp = [['client_id' => 'c1', 'name' => 'A', 'redirect_uris' => ['https://a.example/cb'], 'registration_type' => 'pre_registered']];

        $plan = (new OAuthClientTrustHistoryBuilder)->build($mcp, [$registered, $trusted], [], [], [], ['u1' => 'Admin']);

        $this->assertSame([], $plan->problems);
        $this->assertSame(['OAuthClientRegistered'], $this->classes($plan->events, 'c1'));
        $this->assertSame(1, $plan->counts['redundant_trust_events_skipped']);
        $this->assertTrue($plan->expectations[0]['expected_trusted']);
    }

    public function test_client_without_registration_starts_with_recorded_at_the_first_old_event_and_is_untrusted_without_rule(): void
    {
        $trusted = $this->row(5, 'mcp_client.trusted', 'c2', ['clientId' => 'c2', 'clientName' => 'B', 'trustedByUserId' => 'u', 'trustedByUserName' => 'N'], '2026-12-05 00:00:00');
        $untrusted = $this->row(6, 'mcp_client.untrusted', 'c2', ['clientId' => 'c2', 'untrustedByUserId' => 'u', 'untrustedByUserName' => 'N'], '2026-12-06 00:00:00');

        $plan = (new OAuthClientTrustHistoryBuilder)->build([], [$trusted, $untrusted], [], [], [], []);

        $this->assertSame(['OAuthClientRecorded', 'OAuthClientTrusted', 'OAuthClientUntrusted'], $this->classes($plan->events, 'c2'));
        $this->assertSame('2026-12-05 00:00:00', $plan->events[0]->createdAt);
        $this->assertSame(1, $plan->counts['orphans']);
        $this->assertSame([5, 6], $plan->deleteIds);
    }

    public function test_destination_periods_fold_refresh_policy_and_deleted_destination_gets_an_auto_rule_after_its_history(): void
    {
        $dest = fn (int $id, string $class, array $p) => $this->row($id, $class, 'd', ['redirectUri' => 'https://T.example/cb'] + $p);
        $rows = [
            $dest(1, 'mcp_destination.trusted', ['label' => 'L', 'refreshTokenPolicy' => 'rotate', 'trustedByUserId' => 'u', 'trustedByUserName' => 'N']),
            $dest(2, 'mcp_destination.refresh_policy_changed', ['refreshTokenPolicy' => 'reuse']),
            $dest(3, 'mcp_destination.untrusted', ['untrustedByUserId' => 'u', 'untrustedByUserName' => 'N']),
        ];
        $integration = $this->row(2, 'application_integration.registered', 'i', ['clientId' => 'c3', 'clientName' => 'C', 'clientType' => 'mcp_client', 'isClientVerified' => false, 'redirectUris' => ['https://t.example/cb']]);

        $plan = (new OAuthClientTrustHistoryBuilder)->build([], [], $rows, [$integration], [], []);

        $rule = \App\Domain\Integration\Support\OAuthRedirectUrl::ruleId('https://t.example/cb');
        $this->assertSame(['OAuthAutoTrustRuleRegistered', 'OAuthAutoTrustRuleDeleted', 'OAuthAutoTrustRuleRegistered'], $this->classes($plan->events, $rule));
        $this->assertSame('reuse', $plan->events[0]->event->initialRefreshTokenPolicy);
        $this->assertSame('auto', $plan->events[count($plan->events) - 1]->event->source);
        $this->assertSame(3, $plan->events[count($plan->events) - 1]->sortId);
        $this->assertSame(['clientId' => 'c3', 'clientName' => 'C', 'clientType' => 'mcp_client', 'preRegistered' => false, 'redirectUris' => ['https://t.example/cb']], $plan->integrationRewrites[2]);
    }

    public function test_registered_without_certify_gets_a_trusted_event_when_the_old_judgment_was_trusted_by_the_destination_or_pre_registration(): void
    {
        $reg = fn (int $id, string $c, string $url) => $this->row($id, 'mcp_client.registered', $c, ['clientId' => $c, 'clientName' => $c, 'redirectUris' => [$url], 'isConfidential' => false, 'certify' => false, 'registeredByUserId' => 'u1', 'registeredAt' => 'x']);
        $dest = $this->row(2, 'mcp_destination.trusted', 'd', ['redirectUri' => 'https://z.example/cb', 'label' => 'L', 'refreshTokenPolicy' => 'rotate', 'trustedByUserId' => 'u9', 'trustedByUserName' => 'DestAdmin'], '2026-12-02 00:00:00');
        $mcp = [
            ['client_id' => 'z', 'name' => 'z', 'redirect_uris' => ['https://z.example/cb'], 'registration_type' => 'dynamic'],
            ['client_id' => 'p', 'name' => 'p', 'redirect_uris' => ['https://p.example/cb'], 'registration_type' => 'pre_registered'],
        ];

        $plan = (new OAuthClientTrustHistoryBuilder)->build($mcp, [$reg(1, 'z', 'https://z.example/cb'), $reg(3, 'p', 'https://p.example/cb')], [$dest], [], [], ['u1' => 'Admin1']);

        $this->assertSame([], $plan->problems);
        $this->assertSame(['OAuthClientRegistered', 'OAuthClientTrusted'], $this->classes($plan->events, 'z'));
        $this->assertSame(['OAuthClientRegistered', 'OAuthClientTrusted'], $this->classes($plan->events, 'p'));
        $trustedZ = array_values(array_filter($plan->events, fn (PlannedEvent $e) => $e->aggregateUuid === 'z' && $e->event instanceof \App\Domain\Integration\Events\OAuthClientTrusted))[0];
        $this->assertSame('migrated', $trustedZ->event->trustBasis);
        $this->assertSame('DestAdmin', $trustedZ->event->changedByUserName);
        $this->assertSame(2, $trustedZ->sortId);
        $this->assertSame('2026-12-02 00:00:00', $trustedZ->createdAt);
        $trustedP = array_values(array_filter($plan->events, fn (PlannedEvent $e) => $e->aggregateUuid === 'p' && $e->event instanceof \App\Domain\Integration\Events\OAuthClientTrusted))[0];
        $this->assertSame('Admin1', $trustedP->event->changedByUserName);
        $this->assertSame(2, $plan->counts['trust_events_added_to_keep_judgment']);
    }

    public function test_trusted_new_state_with_untrusted_old_judgment_gets_an_untrusted_event(): void
    {
        // 旧イベントの記録が崩れていて、認定の登録(certify=true)に認定のイベントが無く、事前登録でも認定済みの接続先でもない場合(旧コードでは起こらない)。
        $reg = $this->row(1, 'mcp_client.registered', 'c', ['clientId' => 'c', 'clientName' => 'c', 'redirectUris' => ['https://c.example/cb'], 'isConfidential' => false, 'certify' => true, 'registeredByUserId' => 'u1', 'registeredAt' => 'x']);
        $mcp = [['client_id' => 'c', 'name' => 'c', 'redirect_uris' => ['https://c.example/cb'], 'registration_type' => 'dynamic']];

        $plan = (new OAuthClientTrustHistoryBuilder)->build($mcp, [$reg], [], [], [], ['u1' => 'Admin1']);

        $this->assertSame(['OAuthClientRegistered', 'OAuthClientUntrusted'], $this->classes($plan->events, 'c'));
        $this->assertSame(1, $plan->counts['trust_events_added_to_keep_judgment']);
        $this->assertFalse($plan->expectations[0]['expected_trusted']);
    }

    public function test_unknown_old_event_and_mixed_old_and_new_events_stop_the_plan(): void
    {
        $unknown = $this->row(1, 'mcp_client.bogus', 'c', ['clientId' => 'c']);
        $plan = (new OAuthClientTrustHistoryBuilder)->build([], [$unknown], [], [], [], []);
        $this->assertNotSame([], $plan->problems);
        $this->assertSame([], $plan->deleteIds);

        $trusted = $this->row(2, 'mcp_client.trusted', 'c', ['clientId' => 'c', 'clientName' => 'n', 'trustedByUserId' => 'u', 'trustedByUserName' => 'N']);
        $plan = (new OAuthClientTrustHistoryBuilder)->build([], [$trusted], [], [], ['c' => true], []);
        $this->assertNotSame([], $plan->problems);
    }
}
