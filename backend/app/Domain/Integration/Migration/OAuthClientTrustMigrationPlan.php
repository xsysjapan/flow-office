<?php

namespace App\Domain\Integration\Migration;

/**
 * 旧イベントから作った移行の計画(`OAuthClientTrustHistoryBuilder`の結果。読み取りだけで作る)。
 *
 * - `events`: 新しく入れるイベント(並び済み)。
 * - `deleteIds`: 取り除く旧イベント(`mcp_client.*`・`mcp_destination.*`)の`stored_events.id`。
 * - `integrationRewrites`: `application_integration.registered`の書き換え後のpayload(行ID => payload)。
 * - `affectedAggregateUuids`: 作り直す集約のUUID(スナップショットの削除対象)。
 * - `expectations`: 移行前の判定(旧コードの規則)と、移行後に`ApplicationClientTrustPolicy`で確かめる入力。
 * - `aliveClientIds`・`aliveRuleIds`・`deletedClientIds`: 作り直しの後にReadModelに有る(無い)はずのキー。
 * - `counts`: 診断用の件数(値は含めない)。`problems`: 止める理由(行IDと件数のみ。値は含めない)。
 */
final class OAuthClientTrustMigrationPlan
{
    /**
     * @param  list<PlannedEvent>  $events
     * @param  list<int>  $deleteIds
     * @param  array<int, array<string, mixed>>  $integrationRewrites
     * @param  list<string>  $affectedAggregateUuids
     * @param  list<array{client_id: string, redirect_uris: list<string>, pre_registered: bool, name: string, expected_trusted: bool, ref_event_id: int|null}>  $expectations
     * @param  list<string>  $aliveClientIds
     * @param  list<string>  $deletedClientIds
     * @param  list<string>  $aliveRuleIds
     * @param  array<string, int>  $counts
     * @param  list<string>  $problems
     */
    public function __construct(
        public readonly array $events,
        public readonly array $deleteIds,
        public readonly array $integrationRewrites,
        public readonly array $affectedAggregateUuids,
        public readonly array $expectations,
        public readonly array $aliveClientIds,
        public readonly array $deletedClientIds,
        public readonly array $aliveRuleIds,
        public readonly array $counts,
        public readonly array $problems,
    ) {}
}
