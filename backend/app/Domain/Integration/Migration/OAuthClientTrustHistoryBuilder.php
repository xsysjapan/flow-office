<?php

namespace App\Domain\Integration\Migration;

use App\Domain\Integration\Events\OAuthAutoTrustRuleDeleted;
use App\Domain\Integration\Events\OAuthAutoTrustRuleRegistered;
use App\Domain\Integration\Events\OAuthClientDeleted;
use App\Domain\Integration\Events\OAuthClientRecorded;
use App\Domain\Integration\Events\OAuthClientRegistered;
use App\Domain\Integration\Events\OAuthClientTrusted;
use App\Domain\Integration\Events\OAuthClientUntrusted;
use App\Domain\Integration\Events\OAuthClientUpdated;
use App\Domain\Integration\Services\AutoTrustRulePolicy;
use App\Domain\Integration\Support\McpRefreshTokenPolicy;
use App\Domain\Integration\Support\OAuthClientTrustBasis;
use App\Domain\Integration\Support\OAuthRedirectUrl;
use App\Models\OAuthAutoTrustRule;
use Illuminate\Support\Collection;

/**
 * 旧イベント(`mcp_client.*`・`mcp_destination.*`・`application_integration.registered`の生の行)から、新しいイベント構成
 * (`oauth_client.*`・`oauth_auto_trust_rule.*`)の計画を作る純粋な処理(DBを読まない。docs/changesets/20261227-oauth-client-trust 仕様確定事項F)。
 *
 * 行は `['id' => int, 'aggregate_uuid' => ?string, 'event_class' => string, 'properties' => array, 'created_at' => string, 'meta_created_at' => ?string]`。
 *
 * 変換規則(旧→新):
 * - mcp_client.registered -> oauth_client.registered(certify -> trusted。リフレッシュトークンの更新方式は移行後のルールの評価)
 * - (registeredが無いクライアントの最初の旧イベントの位置) -> oauth_client.recorded(事前登録=pre_registered信頼済み。それ以外は移行後のルールの評価)
 * - mcp_client.updated -> oauth_client.updated / mcp_client.deleted -> oauth_client.deleted
 * - mcp_client.trusted / untrusted -> oauth_client.trusted / untrusted(basis=migrated。状態が変わらないものは作らない)
 * - 移行後の信頼が旧い規則の実効判定(事前登録 または クライアントの認定 または 全URLが認定済みの接続先)と違うクライアントには、
 *   差を埋める oauth_client.trusted / untrusted(basis=migrated)を、そのクライアントの集約の最後に足す(現在の状態をそのまま引き継ぐ)
 * - mcp_client.trust_requested -> 作らない(取り下げはワークフロー側)
 * - mcp_destination.trusted -> oauth_auto_trust_rule.registered(initialTrusted=true・source=migrated。リフレッシュトークンの更新方式は同じ信頼の期間の最後の値)
 * - mcp_destination.untrusted -> oauth_auto_trust_rule.deleted / mcp_destination.refresh_policy_changed -> registeredに畳む
 * - ルールの無いクライアントのURL -> oauth_auto_trust_rule.registered(initialTrusted=false・source=auto)
 * - application_integration.registered: isClientVerified -> preRegistered(payloadの書き換え)
 */
final class OAuthClientTrustHistoryBuilder
{
    public const OLD_CLIENT_CLASSES = [
        'mcp_client.registered', 'mcp_client.updated', 'mcp_client.deleted',
        'mcp_client.trusted', 'mcp_client.untrusted', 'mcp_client.trust_requested',
    ];

    public const OLD_DESTINATION_CLASSES = [
        'mcp_destination.trusted', 'mcp_destination.untrusted', 'mcp_destination.refresh_policy_changed',
    ];

    /**
     * @param  list<array<string, mixed>>  $mcpClients  mcpの一覧(スナップショット)。client_id・name・redirect_uris・registration_type・is_confidential
     * @param  list<array<string, mixed>>  $clientRows  mcp_client.* の行
     * @param  list<array<string, mixed>>  $destinationRows  mcp_destination.* の行
     * @param  list<array<string, mixed>>  $integrationRows  application_integration.registered の行
     * @param  array<string, true>  $existingAggregates  すでに新しいイベントを持つ集約のUUID
     * @param  array<string, string>  $userNames  利用者ID => 氏名
     */
    public function build(array $mcpClients, array $clientRows, array $destinationRows, array $integrationRows, array $existingAggregates, array $userNames): OAuthClientTrustMigrationPlan
    {
        $problems = [];
        $counts = [
            'old_events' => 0, 'targets' => 0, 'recorded' => 0, 'admin_registered' => 0, 'orphans' => 0, 'never_seen' => 0,
            'already_new_style' => 0, 'deleted_clients' => 0, 'trust_requested_dropped' => 0, 'redundant_trust_events_skipped' => 0, 'trust_events_dropped_to_keep_judgment' => 0, 'trust_events_added_to_keep_judgment' => 0,
            'rules_migrated' => 0, 'rules_deleted' => 0, 'rules_auto_created' => 0, 'invalid_destination_rows' => 0,
            'integrations_rewritten' => 0, 'integrations_without_client_id' => 0,
        ];

        $mcpById = [];
        foreach ($mcpClients as $client) {
            $mcpById[(string) ($client['client_id'] ?? '')] = $client;
        }

        // 未知の旧イベントは止める(消さない)。
        $known = array_merge(self::OLD_CLIENT_CLASSES, self::OLD_DESTINATION_CLASSES);
        $clientRows = $this->sortById($clientRows);
        $destinationRows = $this->sortById($destinationRows);
        $deleteIds = [];
        $affected = [];
        foreach ([...$clientRows, ...$destinationRows] as $row) {
            if (! in_array($row['event_class'], $known, true)) {
                $problems[] = "未知の旧イベントがあります(stored_events.id={$row['id']})。";

                continue;
            }
            $deleteIds[] = (int) $row['id'];
            $counts['old_events']++;
            if ($row['aggregate_uuid'] !== null) {
                $affected[(string) $row['aggregate_uuid']] = true;
            }
        }

        /** @var list<PlannedEvent> $planned */
        $planned = [];

        // 1. 接続先 -> 自動信頼ルール
        [$finalRules, $ruleLastRow, $ruleTrustRow] = $this->planRules($destinationRows, $existingAggregates, $planned, $counts, $problems, $affected);
        $evalRules = new Collection;
        foreach ($finalRules as $ruleId => $rule) {
            $evalRules->put($ruleId, (new OAuthAutoTrustRule)->forceFill([
                'rule_id' => $ruleId, 'redirect_url' => $rule['url'], 'label' => $rule['label'],
                'initial_trusted' => true, 'initial_refresh_token_policy' => $rule['policy'],
            ]));
        }

        // 2. クライアント
        $clientRowsBy = [];
        foreach ($clientRows as $row) {
            if (in_array($row['event_class'], self::OLD_CLIENT_CLASSES, true)) {
                $clientRowsBy[(string) ($row['properties']['clientId'] ?? $row['aggregate_uuid'])][] = $row;
            }
        }
        $integrationsBy = [];
        $rewrites = [];
        foreach ($this->sortById($integrationRows) as $row) {
            $p = $row['properties'];
            $clientId = $p['clientId'] ?? null;
            if (is_string($clientId) && $clientId !== '') {
                $integrationsBy[$clientId][] = $row;
            } elseif (($p['clientType'] ?? null) === 'mcp_client') {
                $counts['integrations_without_client_id']++;
            }
            if (array_key_exists('isClientVerified', $p)) {
                $new = [];
                foreach ($p as $key => $value) {
                    if ($key === 'isClientVerified') {
                        if (! array_key_exists('preRegistered', $p)) {
                            $new['preRegistered'] = $value;
                        }

                        continue;
                    }
                    $new[$key] = $value;
                }
                $rewrites[(int) $row['id']] = $new;
                $counts['integrations_rewritten']++;
            }
        }

        $ids = array_values(array_unique(array_merge(array_keys($mcpById), array_keys($clientRowsBy), array_keys($integrationsBy))));
        sort($ids);

        $expectations = [];
        $aliveClients = [];
        $deletedClients = [];
        /** @var array<string, array{row: array<string, mixed>, client_id: string, name: string, url: string}> $candidates */
        $candidates = [];

        foreach ($ids as $clientId) {
            $rows = $clientRowsBy[$clientId] ?? [];
            $appearances = $this->sortById([...$rows, ...($integrationsBy[$clientId] ?? [])]);
            $mcp = $mcpById[$clientId] ?? null;
            $preRegistered = $mcp !== null && ($mcp['registration_type'] ?? null) === 'pre_registered';
            $counts['targets']++;

            if ($appearances === []) {
                // backendがまだ知らないクライアント。記録は作らない(初回の許可で記録される)。判定の予測だけ確かめる。
                $counts['never_seen']++;
                $uris = $this->uris($mcp['redirect_uris'] ?? []);
                $expectations[] = $this->expectation($clientId, $uris, $preRegistered, (string) ($mcp['name'] ?? ''), false, $finalRules, null);

                continue;
            }

            if (isset($existingAggregates[$clientId])) {
                if ($rows !== []) {
                    $problems[] = "旧イベントと新しいイベントが同じクライアントにあります(最初の旧イベント stored_events.id={$rows[0]['id']})。";
                } else {
                    $counts['already_new_style']++;
                }

                continue;
            }

            $first = $appearances[0];
            if ($mcp === null) {
                $counts['orphans']++;
            }

            $registeredRow = null;
            foreach ($rows as $row) {
                if ($row['event_class'] === 'mcp_client.registered') {
                    if ($registeredRow !== null) {
                        $problems[] = "同じクライアントに管理者登録が複数あります(stored_events.id={$row['id']})。";
                    }
                    $registeredRow ??= $row;
                }
            }
            if ($registeredRow !== null && $registeredRow['id'] !== $first['id']) {
                $problems[] = "管理者登録が、そのクライアントの最初のイベントではありません(stored_events.id={$registeredRow['id']})。";

                continue;
            }

            $name = $mcp !== null ? (string) ($mcp['name'] ?? '') : '';
            if ($name === '') {
                $name = $this->lastKnown($appearances, 'clientName');
            }
            $uris = $mcp !== null ? $this->uris($mcp['redirect_uris'] ?? []) : $this->lastKnownUris($appearances);

            $trusted = false;
            $basisAdmin = false;
            $urlsForRules = [];
            if ($registeredRow !== null) {
                $p = $registeredRow['properties'];
                $regUris = $this->uris($p['redirectUris'] ?? []);
                $init = AutoTrustRulePolicy::evaluate($regUris, false, $evalRules);
                $trusted = (bool) ($p['certify'] ?? false);
                $basisAdmin = $trusted;
                $planned[] = $this->planned($registeredRow, 1, $clientId, new OAuthClientRegistered(
                    clientId: $clientId,
                    clientName: (string) ($p['clientName'] ?? $name),
                    redirectUris: $regUris,
                    isConfidential: (bool) ($p['isConfidential'] ?? false),
                    trusted: $trusted,
                    refreshTokenPolicy: $init->refreshTokenPolicy,
                    registeredByUserId: (string) ($p['registeredByUserId'] ?? ''),
                    registeredByUserName: (string) ($userNames[(string) ($p['registeredByUserId'] ?? '')] ?? ''),
                    registeredAt: (string) ($p['registeredAt'] ?? ''),
                ));
                $counts['admin_registered']++;
                $urlsForRules = $regUris;
                $candidateName = (string) ($p['clientName'] ?? $name);
            } else {
                $init = AutoTrustRulePolicy::evaluate($uris, $preRegistered, $evalRules);
                $trusted = $init->trusted;
                $planned[] = $this->planned($first, 0, $clientId, new OAuthClientRecorded(
                    clientId: $clientId,
                    clientName: $name,
                    redirectUris: $uris,
                    trusted: $init->trusted,
                    trustBasis: $init->trustBasis,
                    ruleIds: $init->ruleIds,
                    ruleSnapshots: $init->ruleSnapshots,
                    refreshTokenPolicy: $init->refreshTokenPolicy,
                ));
                $counts['recorded']++;
                $urlsForRules = $uris;
                $candidateName = $name;
            }

            // 旧規則で、クライアントの認定が解除されていても(事前登録・認定済みの接続先で)信頼済みだったものは、解除を移さない
            // (判定を変えない。移行後の評価でも信頼済みになる場合だけ)。
            $oldFinalTrusted = false;
            foreach ($rows as $row) {
                if ($row['event_class'] === 'mcp_client.trusted') {
                    $oldFinalTrusted = true;
                } elseif ($row['event_class'] === 'mcp_client.untrusted') {
                    $oldFinalTrusted = false;
                }
            }
            $keepJudgment = ! $oldFinalTrusted && $trusted
                && $this->expectation($clientId, $uris, $preRegistered, $name, false, $finalRules, null)['expected_trusted'];

            $deleted = false;
            $oldTrusted = false;
            foreach ($rows as $row) {
                if ($keepJudgment && in_array($row['event_class'], ['mcp_client.trusted', 'mcp_client.untrusted'], true)) {
                    $counts['trust_events_dropped_to_keep_judgment']++;

                    continue;
                }
                $p = $row['properties'];
                switch ($row['event_class']) {
                    case 'mcp_client.updated':
                        $planned[] = $this->planned($row, 2, $clientId, new OAuthClientUpdated($clientId, (string) ($p['clientName'] ?? ''), $this->uris($p['redirectUris'] ?? []), (string) ($p['updatedByUserId'] ?? '')));
                        break;
                    case 'mcp_client.trusted':
                        $oldTrusted = true;
                        if ($trusted && $basisAdmin) {
                            $counts['redundant_trust_events_skipped']++;
                            break;
                        }
                        $trusted = true;
                        $basisAdmin = false;
                        $planned[] = $this->planned($row, 2, $clientId, new OAuthClientTrusted($clientId, OAuthClientTrustBasis::MIGRATED, (string) ($p['trustedByUserId'] ?? ''), (string) ($p['trustedByUserName'] ?? '')));
                        break;
                    case 'mcp_client.untrusted':
                        $oldTrusted = false;
                        if (! $trusted) {
                            $counts['redundant_trust_events_skipped']++;
                            break;
                        }
                        $trusted = false;
                        $basisAdmin = false;
                        $planned[] = $this->planned($row, 2, $clientId, new OAuthClientUntrusted($clientId, OAuthClientTrustBasis::MIGRATED, (string) ($p['untrustedByUserId'] ?? ''), (string) ($p['untrustedByUserName'] ?? '')));
                        break;
                    case 'mcp_client.deleted':
                        $deleted = true;
                        $planned[] = $this->planned($row, 2, $clientId, new OAuthClientDeleted($clientId, (string) ($p['clientName'] ?? ''), (string) ($p['deletedByUserId'] ?? '')));
                        break;
                    case 'mcp_client.trust_requested':
                        $counts['trust_requested_dropped']++;
                        break;
                }
            }
            $affected[$clientId] = true;

            // 現在の状態をそのまま引き継ぐ: 移行後の信頼が旧い規則の判定と違うときは、差を埋めるイベントを足す(止めない)。
            if (! $deleted) {
                $expectedTrusted = $this->expectation($clientId, $uris, $preRegistered, $name, $oldTrusted, $finalRules, null)['expected_trusted'];
                if ($trusted !== $expectedTrusted) {
                    $lastRow = $first;
                    foreach ($rows as $row) {
                        if ($row['id'] > $lastRow['id']) {
                            $lastRow = $row;
                        }
                    }
                    $fp = $first['properties'];
                    $actorId = (string) ($fp['registeredByUserId'] ?? $fp['trustedByUserId'] ?? '');
                    $actorName = (string) ($userNames[$actorId] ?? $fp['trustedByUserName'] ?? '');
                    $at = $lastRow;
                    if ($expectedTrusted) {
                        // 旧い判定の根拠(認定済みの接続先の最後の認定イベント)の認定者を使う。無ければ最初のイベントの操作者。
                        $basisRow = null;
                        if (! $preRegistered) {
                            foreach ($uris as $uri) {
                                $normalized = OAuthRedirectUrl::normalize($uri);
                                $r = $normalized === null ? null : ($ruleTrustRow[OAuthRedirectUrl::ruleId($normalized)] ?? null);
                                if ($r !== null && ($basisRow === null || $r['id'] > $basisRow['id'])) {
                                    $basisRow = $r;
                                }
                            }
                        }
                        if ($basisRow !== null) {
                            $actorId = (string) ($basisRow['properties']['trustedByUserId'] ?? '');
                            $actorName = (string) ($basisRow['properties']['trustedByUserName'] ?? '');
                            if ($basisRow['id'] > $lastRow['id']) {
                                $at = $basisRow;
                            }
                        }
                        $event = new OAuthClientTrusted($clientId, OAuthClientTrustBasis::MIGRATED, $actorId, $actorName);
                    } else {
                        $event = new OAuthClientUntrusted($clientId, OAuthClientTrustBasis::MIGRATED, $actorId, $actorName);
                    }
                    $planned[] = $this->planned($at, 3, $clientId, $event);
                    $counts['trust_events_added_to_keep_judgment']++;
                }
            }

            if ($deleted) {
                $counts['deleted_clients']++;
                $deletedClients[] = $clientId;
            } else {
                $aliveClients[] = $clientId;
                $expectations[] = $this->expectation($clientId, $uris, $preRegistered, $name, $oldTrusted, $finalRules, (int) $appearances[count($appearances) - 1]['id']);
            }

            foreach ($urlsForRules as $url) {
                $normalized = OAuthRedirectUrl::normalize($url);
                if ($normalized === null) {
                    continue;
                }
                $ruleId = OAuthRedirectUrl::ruleId($normalized);
                if (isset($finalRules[$ruleId])) {
                    continue;
                }
                if (! isset($candidates[$ruleId]) || $candidates[$ruleId]['row']['id'] > $first['id']) {
                    $candidates[$ruleId] = ['row' => $first, 'client_id' => $clientId, 'name' => $candidateName, 'url' => $normalized];
                }
            }
        }

        // 3. ルールの無いURLの自動作成(そのクライアントの最初のイベントの位置。同じURLの接続先の履歴より前にならないようにする)
        $aliveRules = array_keys($finalRules);
        foreach ($candidates as $ruleId => $cand) {
            if (isset($existingAggregates[$ruleId])) {
                continue;
            }
            $row = $cand['row'];
            $last = $ruleLastRow[$ruleId] ?? null;
            if ($last !== null && $last['id'] > $row['id']) {
                $row = $last;
            }
            $label = mb_substr($cand['name'] !== '' ? $cand['name'] : $cand['url'], 0, 255);
            $planned[] = $this->planned($row, 1, $ruleId, new OAuthAutoTrustRuleRegistered(
                ruleId: $ruleId, redirectUrl: $cand['url'], label: $label, initialTrusted: false,
                initialRefreshTokenPolicy: McpRefreshTokenPolicy::ROTATE, source: 'auto', firstClientId: $cand['client_id'],
            ));
            $aliveRules[] = $ruleId;
            $affected[$ruleId] = true;
            $counts['rules_auto_created']++;
        }

        usort($planned, fn (PlannedEvent $a, PlannedEvent $b) => [$a->sortId, $a->order] <=> [$b->sortId, $b->order]);

        return new OAuthClientTrustMigrationPlan(
            events: $planned,
            deleteIds: $deleteIds,
            integrationRewrites: $rewrites,
            affectedAggregateUuids: array_keys($affected),
            expectations: $expectations,
            aliveClientIds: $aliveClients,
            deletedClientIds: $deletedClients,
            aliveRuleIds: array_values(array_unique($aliveRules)),
            counts: $counts,
            problems: $problems,
        );
    }

    /**
     * 接続先の履歴をルールに畳む。信頼のたびに registered、解除で deleted。リフレッシュトークンの更新方式は、同じ信頼の期間の最後の値。
     *
     * @param  list<array<string, mixed>>  $destinationRows
     * @param  list<PlannedEvent>  $planned
     * @return array{0: array<string, array{url: string, label: string, policy: string}>, 1: array<string, array<string, mixed>>, 2: array<string, array<string, mixed>>}  最後のルール・最後の行・信頼中のルールの認定の行
     */
    private function planRules(array $destinationRows, array $existingAggregates, array &$planned, array &$counts, array &$problems, array &$affected): array
    {
        $byRule = [];
        foreach ($destinationRows as $row) {
            if (! in_array($row['event_class'], self::OLD_DESTINATION_CLASSES, true)) {
                continue;
            }
            $url = OAuthRedirectUrl::normalize((string) ($row['properties']['redirectUri'] ?? ''));
            if ($url === null) {
                $counts['invalid_destination_rows']++;

                continue;
            }
            $byRule[OAuthRedirectUrl::ruleId($url)]['url'] = $url;
            $byRule[OAuthRedirectUrl::ruleId($url)]['rows'][] = $row;
        }

        $final = [];
        $lastRow = [];
        $trustRow = [];
        foreach ($byRule as $ruleId => $group) {
            if (isset($existingAggregates[$ruleId])) {
                $problems[] = "旧い接続先の履歴と、新しい自動信頼ルールのイベントが同じURLにあります(最初の旧イベント stored_events.id={$group['rows'][0]['id']})。";

                continue;
            }
            $open = null;
            $periods = [];
            foreach ($group['rows'] as $row) {
                $p = $row['properties'];
                $lastRow[$ruleId] = $row;
                switch ($row['event_class']) {
                    case 'mcp_destination.trusted':
                        $open ??= ['row' => $row, 'label' => (string) ($p['label'] ?? ''), 'policy' => $this->policy($p['refreshTokenPolicy'] ?? null), 'close' => null];
                        break;
                    case 'mcp_destination.refresh_policy_changed':
                        if ($open !== null) {
                            $open['policy'] = $this->policy($p['refreshTokenPolicy'] ?? null);
                        }
                        break;
                    case 'mcp_destination.untrusted':
                        if ($open !== null) {
                            $open['close'] = $row;
                            $periods[] = $open;
                            $open = null;
                        }
                        break;
                }
            }
            if ($open !== null) {
                $periods[] = $open;
                $final[$ruleId] = ['url' => $group['url'], 'label' => $open['label'], 'policy' => $open['policy']];
                $trustRow[$ruleId] = $open['row'];
            }
            foreach ($periods as $period) {
                $p = $period['row']['properties'];
                $planned[] = $this->planned($period['row'], 0, $ruleId, new OAuthAutoTrustRuleRegistered(
                    ruleId: $ruleId, redirectUrl: $group['url'], label: $period['label'], initialTrusted: true,
                    initialRefreshTokenPolicy: $period['policy'], source: 'migrated',
                    createdByUserId: (string) ($p['trustedByUserId'] ?? ''), createdByUserName: (string) ($p['trustedByUserName'] ?? ''),
                ));
                $counts['rules_migrated']++;
                if ($period['close'] !== null) {
                    $c = $period['close']['properties'];
                    $planned[] = $this->planned($period['close'], 0, $ruleId, new OAuthAutoTrustRuleDeleted(
                        ruleId: $ruleId, redirectUrl: $group['url'],
                        deletedByUserId: (string) ($c['untrustedByUserId'] ?? ''), deletedByUserName: (string) ($c['untrustedByUserName'] ?? ''),
                    ));
                    $counts['rules_deleted']++;
                }
            }
            $affected[$ruleId] = true;
        }

        return [$final, $lastRow, $trustRow];
    }

    /**
     * 移行前の判定(旧コードの規則: 事前登録 OR クライアントの認定 OR 全URLが認定済みの接続先)と、移行後に確かめる入力。
     *
     * @param  array<string, array{url: string, label: string, policy: string}>  $finalRules
     * @param  list<string>  $uris
     * @return array{client_id: string, redirect_uris: list<string>, pre_registered: bool, name: string, expected_trusted: bool, ref_event_id: int|null}
     */
    private function expectation(string $clientId, array $uris, bool $preRegistered, string $name, bool $oldClientTrusted, array $finalRules, ?int $refEventId): array
    {
        $allDestinations = $uris !== [];
        foreach ($uris as $uri) {
            $normalized = OAuthRedirectUrl::normalize($uri);
            if ($normalized === null || ! isset($finalRules[OAuthRedirectUrl::ruleId($normalized)])) {
                $allDestinations = false;
            }
        }

        return [
            'client_id' => $clientId, 'redirect_uris' => $uris, 'pre_registered' => $preRegistered, 'name' => $name,
            'expected_trusted' => $preRegistered || $oldClientTrusted || $allDestinations, 'ref_event_id' => $refEventId,
        ];
    }

    /** @param  array<string, mixed>  $row */
    private function planned(array $row, int $order, string $uuid, \Spatie\EventSourcing\StoredEvents\ShouldBeStored $event): PlannedEvent
    {
        $createdAt = (string) $row['created_at'];

        return new PlannedEvent((int) $row['id'], $order, $uuid, $event, $createdAt, (string) ($row['meta_created_at'] ?? $createdAt));
    }

    private function policy(mixed $value): string
    {
        return in_array($value, McpRefreshTokenPolicy::values(), true) ? (string) $value : McpRefreshTokenPolicy::ROTATE;
    }

    /** @return list<string> */
    private function uris(mixed $value): array
    {
        return is_array($value) ? array_values(array_map('strval', $value)) : [];
    }

    /** @param  list<array<string, mixed>>  $rows */
    private function lastKnown(array $rows, string $key): string
    {
        foreach (array_reverse($rows) as $row) {
            $value = $row['properties'][$key] ?? null;
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return '';
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<string>
     */
    private function lastKnownUris(array $rows): array
    {
        foreach (array_reverse($rows) as $row) {
            $value = $row['properties']['redirectUris'] ?? null;
            if (is_array($value) && $value !== []) {
                return $this->uris($value);
            }
        }

        return [];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function sortById(array $rows): array
    {
        usort($rows, fn (array $a, array $b) => $a['id'] <=> $b['id']);

        return array_values($rows);
    }
}
