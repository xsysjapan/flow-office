<?php

namespace App\Domain\Integration\Migration;

use App\Domain\EventSourcing\CommandBus;
use App\Domain\EventSourcing\Rebuild\ReadModelRebuilder;
use App\Domain\EventSourcing\Rebuild\StoredEventTimestampColumns;
use App\Domain\Integration\Services\ApplicationClientTrustPolicy;
use App\Domain\Integration\Services\McpAdminClient;
use App\Domain\Integration\Services\McpAdminException;
use App\Domain\Workflow\Commands\CancelWorkflowRequest;
use App\Models\OAuthAutoTrustRule;
use App\Models\OAuthClientState;
use App\Models\WorkflowRequest;
use App\Models\WorkflowRequestStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Spatie\EventSourcing\Enums\MetaData;
use Spatie\EventSourcing\EventSerializers\JsonEventSerializer;
use Throwable;

/**
 * 認定の一本化(変更セット 20261227-oauth-client-trust 仕様確定事項F)の移行。旧イベント(`mcp_client.*`・`mcp_destination.*`)を
 * 新しいイベント構成(`oauth_client.*`・`oauth_auto_trust_rule.*`)で`stored_events`に作り直す。移行イベントは作らない。
 *
 * - 旧イベントは生の行として読む(クラスは無い)。旧3表(`mcp_trusted_*`・`mcp_trust_request_links`)は読まない(イベントから導ける)。
 * - 試し実行: mcpの一覧を取得してスナップショットに保存し、計画を作り、トランザクションの中で全てを仮に当てて作り直しと検証をしてからロールバックする。
 *   mcpに接続できなければ止める。
 * - 本実行: 保存済みのスナップショットがあり、関係するイベントの件数・最大IDが変わっていなければそれを使う(mcpには接続しない)。
 *   無い・合わないときは、試し実行と同じ方法でmcpの一覧を取得して続ける(保存に失敗しても警告だけで続ける。mcpに接続できなければ止める)。
 *   バックアップ表を作ってから、1トランザクションで 未完了の認定依頼の取り下げ・旧イベントの削除・新イベントの挿入・連携の書き換え・
 *   ReadModelの作り直し・検証 を行う。検証が合わなければ全て戻る。
 * - 新しいイベントの`stored_events.id`は末尾から採番する(新しいイベント同士は元の発生順。`created_at`は元の旧イベントの値)。版は集約ごとに1から振り直す。
 * - 対象が無ければ何もしない(冪等)。診断・要約には秘密や値を出さず、件数と行IDだけを出す。
 */
final class OAuthClientTrustMigrator
{
    public const SNAPSHOT_PATH = 'oauth-client-trust-migration/mcp-clients-snapshot.json';

    public const BACKUP_PREFIX = 'stored_events_backup_oauth_trust_';

    /** 作り直しで変わってよいReadModelのテーブル。これ以外が変わるなら止める。 */
    public const EXPECTED_CHANGED_TABLES = ['oauth_client_states', 'oauth_auto_trust_rules'];

    public const CANCEL_REASON = '認定の依頼の廃止(OAuth2クライアントの信頼への一本化)に伴い、取り下げました。';

    public function __construct(
        private readonly ReadModelRebuilder $rebuilder,
        private readonly McpAdminClient $mcp,
        private readonly OAuthClientTrustHistoryBuilder $builder,
        private readonly ApplicationClientTrustPolicy $trustPolicy,
        private readonly CommandBus $commandBus,
    ) {}

    /** @return array<string, mixed> */
    public function migrate(bool $dryRun, float $startedAt): array
    {
        $summary = [
            'status' => 'nothing', 'dry_run' => $dryRun, 'problems' => [], 'counts' => [], 'old_events' => [], 'new_events' => [],
            'backup_table' => null, 'tables' => [], 'changed_tables' => 0, 'snapshot_taken_at' => null, 'snapshot_clients' => 0,
            'snapshot_source' => $dryRun ? 'live_dry_run' : null, 'warnings' => [],
        ];

        $workflows = $this->unfinishedTrustRequests();
        if (! $this->hasWork() && $workflows === []) {
            return $summary;
        }

        $fingerprint = $this->fingerprint();
        $snapshot = null;
        if (! $dryRun) {
            $raw = Storage::disk('local')->exists(self::SNAPSHOT_PATH) ? Storage::disk('local')->get(self::SNAPSHOT_PATH) : null;
            $saved = $raw === null ? null : json_decode($raw, true);
            if (is_array($saved) && isset($saved['clients'], $saved['fingerprint'])) {
                if ($saved['fingerprint'] === $fingerprint) {
                    $snapshot = $saved;
                    $summary['snapshot_source'] = 'saved';
                } else {
                    $summary['snapshot_source'] = 'live_fingerprint_changed';
                }
            } else {
                $summary['snapshot_source'] = 'live_no_snapshot';
            }
        }
        if ($snapshot === null) {
            try {
                $snapshot = $this->takeSnapshot($fingerprint);
            } catch (McpAdminException) {
                return $this->blocked($summary, ['mcpに接続できませんでした。mcpの設定(MCP_ADMIN_BASE_URL・MCP_ADMIN_SHARED_SECRET)と起動を確かめてください。何も変更していません。']);
            }
            $failure = $this->saveSnapshot($snapshot);
            if ($failure !== null) {
                $path = Storage::disk('local')->path(self::SNAPSHOT_PATH);
                if ($dryRun) {
                    return $this->blocked($summary, ['スナップショットを保存できませんでした。保存先: '.$path.'(storage/app/private が書き込めるか確かめてください)。'.$failure.'何も変更していません。']);
                }
                $summary['warnings'][] = 'スナップショットを保存できませんでした(保存先: '.$path.')。本実行は取得した一覧で続けます。'.$failure;
            }
        }
        $summary['snapshot_taken_at'] = $snapshot['taken_at'] ?? null;
        $summary['snapshot_clients'] = count($snapshot['clients']);
        ReadModelRebuilder::heartbeat();

        $plan = $this->plan($snapshot['clients']);
        $summary['counts'] = $plan->counts + ['unfinished_trust_requests' => count($workflows)];
        $summary['old_events'] = $this->oldEventCounts();
        $summary['new_events'] = $this->newEventCounts($plan);
        if ($plan->problems !== []) {
            return $this->blocked($summary, $plan->problems);
        }

        if (! $dryRun) {
            $summary['backup_table'] = $this->createBackup($plan);
        }

        Schema::disableForeignKeyConstraints();
        $level = DB::transactionLevel();
        try {
            DB::beginTransaction();
            $this->apply($plan, $workflows);
            ReadModelRebuilder::heartbeat();
            $rebuild = $this->rebuilder->rebuild(false, $startedAt);
            $summary['tables'] = $rebuild['tables'];
            $summary['changed_tables'] = $rebuild['changed_tables'];
            $problems = $this->verify($plan, $rebuild['tables']);

            if ($problems !== [] || $dryRun) {
                while (DB::transactionLevel() > $level) {
                    DB::rollBack();
                }
            } else {
                DB::commit();
            }
        } catch (Throwable $e) {
            while (DB::transactionLevel() > $level) {
                DB::rollBack();
            }
            throw $e;
        } finally {
            Schema::enableForeignKeyConstraints();
        }

        if ($problems !== []) {
            return $this->blocked($summary, $problems);
        }

        $summary['status'] = 'done';
        if (! $dryRun) {
            Storage::disk('local')->delete(self::SNAPSHOT_PATH);
        }

        return $summary;
    }

    /**
     * mcpの一覧を取得してスナップショットの配列にする(試し実行・本実行で共通)。取得に失敗したら McpAdminException。
     *
     * @param  array<string, int|null>  $fingerprint
     * @return array<string, mixed>
     */
    private function takeSnapshot(array $fingerprint): array
    {
        return ['taken_at' => now()->toIso8601String(), 'fingerprint' => $fingerprint, 'clients' => $this->whitelist($this->mcp->list())];
    }

    /** スナップショットを保存して読み直す。成功なら null、失敗なら診断用の原因(空文字のこともある)を返す。 */
    private function saveSnapshot(array $snapshot): ?string
    {
        $json = json_encode($snapshot, JSON_THROW_ON_ERROR);
        try {
            $disk = Storage::disk('local');
            if ($disk->put(self::SNAPSHOT_PATH, $json) !== true) {
                return '';
            }
            if (! $disk->exists(self::SNAPSHOT_PATH) || $disk->get(self::SNAPSHOT_PATH) !== $json) {
                return '';
            }
        } catch (Throwable $e) {
            return '原因: '.$e::class.': '.$e->getMessage().'。';
        }

        return null;
    }

    /**
     * @param  list<array<string, mixed>>  $clients
     */
    public function plan(array $clients): OAuthClientTrustMigrationPlan
    {
        $oldClientRows = $this->rowsLike(['mcp_client.%']);
        $oldDestinationRows = $this->rowsLike(['mcp_destination.%']);
        $integrationRows = [];
        foreach (DB::table('stored_events')->where('event_class', 'application_integration.registered')->orderBy('id')->get() as $row) {
            $integrationRows[] = $this->normalize($row);
        }

        $existing = [];
        foreach (DB::table('stored_events')->where(fn ($q) => $q->where('event_class', 'like', 'oauth_client.%')->orWhere('event_class', 'like', 'oauth_auto_trust_rule.%'))->distinct()->pluck('aggregate_uuid') as $uuid) {
            $existing[(string) $uuid] = true;
        }

        $userIds = [];
        foreach ($oldClientRows as $row) {
            if (($row['properties']['registeredByUserId'] ?? null) !== null) {
                $userIds[] = (string) $row['properties']['registeredByUserId'];
            }
        }
        $names = $userIds === [] ? [] : DB::table('users')->whereIn('id', array_unique($userIds))->pluck('name', 'id')->map(fn ($n) => (string) $n)->all();

        return $this->builder->build($clients, $oldClientRows, $oldDestinationRows, $integrationRows, $existing, $names);
    }

    /** 旧イベント・未書き換えの連携・未完了の認定依頼のどれかがあるか。 */
    public function hasWork(): bool
    {
        return DB::table('stored_events')->whereIn('event_class', [...OAuthClientTrustHistoryBuilder::OLD_CLIENT_CLASSES, ...OAuthClientTrustHistoryBuilder::OLD_DESTINATION_CLASSES])->exists()
            || DB::table('stored_events')->where('event_class', 'application_integration.registered')->where('event_properties', 'like', '%"isClientVerified"%')->exists();
    }

    /** @return list<WorkflowRequest> */
    private function unfinishedTrustRequests(): array
    {
        return WorkflowRequest::query()
            ->where('subject_type', 'mcp_client')
            ->whereIn('status', WorkflowRequestStatus::cancellable())
            ->orderBy('id')
            ->get()
            ->all();
    }

    /**
     * @param  list<WorkflowRequest>  $workflows
     */
    private function apply(OAuthClientTrustMigrationPlan $plan, array $workflows): void
    {
        // 未完了の認定依頼を、既存の取消の経路(システム操作)で取り下げる。
        foreach ($workflows as $workflow) {
            $this->commandBus->dispatch(new CancelWorkflowRequest(
                workflowRequestId: $workflow->id,
                cancelledByUserId: $workflow->applicant_user_id,
                reason: self::CANCEL_REASON,
                viaReactor: true,
                initiatedByUserId: $workflow->applicant_user_id,
            ));
        }

        foreach (array_chunk($plan->deleteIds, 500) as $chunk) {
            DB::table('stored_events')->whereIn('id', $chunk)->delete();
        }
        foreach (array_chunk($plan->affectedAggregateUuids, 500) as $chunk) {
            DB::table('snapshots')->whereIn('aggregate_uuid', $chunk)->delete();
        }

        $classNames = array_flip((array) config('event-sourcing.event_class_map'));
        $serializer = app(JsonEventSerializer::class);
        $versions = [];
        foreach ($plan->events as $index => $planned) {
            $uuid = $planned->aggregateUuid;
            $version = $versions[$uuid] = ($versions[$uuid] ?? 0) + 1;
            $meta = [
                MetaData::CREATED_AT => $planned->metaCreatedAt,
                MetaData::AGGREGATE_ROOT_UUID => $uuid,
                MetaData::AGGREGATE_ROOT_VERSION => $version,
            ];
            $id = DB::table('stored_events')->insertGetId([
                'aggregate_uuid' => $uuid,
                'aggregate_version' => $version,
                'event_version' => $planned->event->eventVersion(),
                'event_class' => $classNames[get_class($planned->event)],
                'event_properties' => $serializer->serialize(clone $planned->event),
                'meta_data' => json_encode($meta),
                'created_at' => $planned->createdAt,
            ]);
            $meta[MetaData::STORED_EVENT_ID] = $id;
            DB::table('stored_events')->where('id', $id)->update(['meta_data' => json_encode($meta), ...StoredEventTimestampColumns::keepCurrent('stored_events')]);
            if ($index % 500 === 499) {
                ReadModelRebuilder::heartbeat();
            }
        }

        foreach ($plan->integrationRewrites as $id => $properties) {
            DB::table('stored_events')->where('id', $id)->update([
                'event_properties' => json_encode($properties, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                ...StoredEventTimestampColumns::keepCurrent('stored_events'),
            ]);
        }
    }

    /**
     * 作り直しの後の検証(トランザクションの中)。問題の一覧を返す(値は含めない)。
     *
     * @param  list<array{table: string, before: int, after: int, changed: bool}>  $tables
     * @return list<string>
     */
    private function verify(OAuthClientTrustMigrationPlan $plan, array $tables): array
    {
        $problems = [];

        $remaining = $this->rowsLike(['mcp_client.%', 'mcp_destination.%']);
        if ($remaining !== []) {
            $problems[] = '旧イベントが'.count($remaining).'件残っています。';
        }
        if (DB::table('stored_events')->where('event_class', 'application_integration.registered')->where('event_properties', 'like', '%"isClientVerified"%')->exists()) {
            $problems[] = '連携の登録イベントに isClientVerified が残っています。';
        }

        $unexpected = array_values(array_map(
            fn (array $row) => $row['table'],
            array_filter($tables, fn (array $row) => $row['changed'] && ! in_array($row['table'], self::EXPECTED_CHANGED_TABLES, true)),
        ));
        if ($unexpected !== []) {
            $problems[] = '作り直しで、想定外のテーブルが変わります: '.implode(', ', $unexpected).'。移行の前に、作り直しの試し実行で差分が0になることを確かめてください。';
        }

        $aliveClients = OAuthClientState::query()->whereIn('client_id', $plan->aliveClientIds)->count();
        if ($aliveClients !== count($plan->aliveClientIds)) {
            $problems[] = 'OAuth2クライアントの状態の行が足りません(期待 '.count($plan->aliveClientIds).'件、実際 '.$aliveClients.'件)。';
        }
        if ($plan->deletedClientIds !== [] && OAuthClientState::query()->whereIn('client_id', $plan->deletedClientIds)->exists()) {
            $problems[] = '削除済みのOAuth2クライアントの行が残っています。';
        }
        $aliveRules = OAuthAutoTrustRule::query()->whereIn('rule_id', $plan->aliveRuleIds)->count();
        if ($aliveRules !== count($plan->aliveRuleIds)) {
            $problems[] = '自動信頼ルールの行が足りません(期待 '.count($plan->aliveRuleIds).'件、実際 '.$aliveRules.'件)。';
        }

        $mismatches = [];
        $details = [];
        foreach ($plan->expectations as $expectation) {
            $state = $this->trustPolicy->stateOf($expectation['client_id'], $expectation['redirect_uris'], $expectation['pre_registered'], $expectation['name']);
            if ($state->trusted !== $expectation['expected_trusted']) {
                $mismatches[] = $expectation['ref_event_id'];
                $details[] = $expectation['client_id'].'(旧='.($expectation['expected_trusted'] ? '信頼済み' : '未信頼').'・移行後='.($state->trusted ? '信頼済み' : '未信頼').')';
            }
        }
        if ($mismatches !== []) {
            $refs = array_values(array_filter($mismatches, fn ($id) => $id !== null));
            $problems[] = '差を埋めたあとも、移行後の信頼が旧い判定と一致しないOAuth2クライアントが'.count($mismatches).'件あります: '
                .implode(', ', array_slice($details, 0, 20)).'。'
                .($refs === [] ? '' : '(最後の旧イベントの stored_events.id: '.implode(', ', array_slice($refs, 0, 20)).')');
        }

        return $problems;
    }

    /** 本実行の前のバックアップ(取り除く旧イベントと書き換える連携の登録イベントの行)。表名を返す。 */
    private function createBackup(OAuthClientTrustMigrationPlan $plan): string
    {
        $table = self::BACKUP_PREFIX.now()->format('YmdHis');
        if (Schema::hasTable($table)) {
            throw new RuntimeException("バックアップ表 {$table} が既に存在します。");
        }
        $ids = array_map('intval', [...$plan->deleteIds, ...array_keys($plan->integrationRewrites)]);

        if (DB::getDriverName() === 'mysql') {
            DB::statement("CREATE TABLE `{$table}` LIKE `stored_events`");
        } else {
            DB::statement("CREATE TABLE `{$table}` AS SELECT * FROM `stored_events` WHERE 0");
        }
        foreach (array_chunk($ids, 500) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '?'));
            DB::insert("INSERT INTO `{$table}` SELECT * FROM `stored_events` WHERE `id` IN ({$placeholders})", $chunk);
        }
        $copied = DB::table($table)->count();
        if ($copied !== count($ids)) {
            throw new RuntimeException('バックアップの行数が一致しません(期待 '.count($ids)."件、実際 {$copied}件)。");
        }

        return $table;
    }

    /** @return array<string, int|null> 関係するイベントの件数・最大ID・未完了の認定依頼の件数(スナップショット後の増加の検出用) */
    private function fingerprint(): array
    {
        $row = DB::table('stored_events')
            ->where(fn ($q) => $q->whereIn('event_class', [...OAuthClientTrustHistoryBuilder::OLD_CLIENT_CLASSES, ...OAuthClientTrustHistoryBuilder::OLD_DESTINATION_CLASSES, 'application_integration.registered'])
                ->orWhere('event_class', 'like', 'oauth_client.%')
                ->orWhere('event_class', 'like', 'oauth_auto_trust_rule.%'))
            ->selectRaw('count(*) as c, max(id) as m')
            ->first();

        return ['events' => (int) $row->c, 'max_id' => $row->m === null ? null : (int) $row->m, 'trust_requests' => count($this->unfinishedTrustRequests())];
    }

    /**
     * @param  list<string>  $patterns
     * @return list<array<string, mixed>>
     */
    private function rowsLike(array $patterns): array
    {
        $rows = [];
        $query = DB::table('stored_events')->where(function ($q) use ($patterns): void {
            foreach ($patterns as $pattern) {
                $q->orWhere('event_class', 'like', $pattern);
            }
        })->orderBy('id');
        foreach ($query->get() as $row) {
            $prefixes = array_map(fn ($p) => rtrim($p, '%'), $patterns);
            foreach ($prefixes as $prefix) {
                if (str_starts_with($row->event_class, $prefix)) {
                    $rows[] = $this->normalize($row);
                    break;
                }
            }
        }

        return $rows;
    }

    /** @return array<string, mixed> */
    private function normalize(object $row): array
    {
        $meta = json_decode((string) $row->meta_data, true);

        return [
            'id' => (int) $row->id,
            'aggregate_uuid' => $row->aggregate_uuid,
            'event_class' => $row->event_class,
            'properties' => (array) json_decode((string) $row->event_properties, true),
            'created_at' => (string) $row->created_at,
            'meta_created_at' => is_array($meta) ? ($meta[MetaData::CREATED_AT] ?? null) : null,
        ];
    }

    /** @return array<string, int> */
    private function oldEventCounts(): array
    {
        return DB::table('stored_events')
            ->whereIn('event_class', [...OAuthClientTrustHistoryBuilder::OLD_CLIENT_CLASSES, ...OAuthClientTrustHistoryBuilder::OLD_DESTINATION_CLASSES])
            ->selectRaw('event_class, count(*) as c')->groupBy('event_class')->orderBy('event_class')
            ->pluck('c', 'event_class')->map(fn ($c) => (int) $c)->all();
    }

    /** @return array<string, int> */
    private function newEventCounts(OAuthClientTrustMigrationPlan $plan): array
    {
        $names = array_flip((array) config('event-sourcing.event_class_map'));
        $counts = [];
        foreach ($plan->events as $planned) {
            $name = $names[get_class($planned->event)];
            $counts[$name] = ($counts[$name] ?? 0) + 1;
        }
        ksort($counts);

        return $counts;
    }

    /**
     * @param  array<int, array<string, mixed>>  $list
     * @return list<array<string, mixed>>
     */
    private function whitelist(array $list): array
    {
        return array_values(array_map(fn (array $c) => [
            'client_id' => (string) ($c['client_id'] ?? ''),
            'name' => (string) ($c['name'] ?? ''),
            'redirect_uris' => array_values((array) ($c['redirect_uris'] ?? [])),
            'registration_type' => $c['registration_type'] ?? null,
            'is_confidential' => (bool) ($c['is_confidential'] ?? false),
        ], $list));
    }

    /**
     * @param  array<string, mixed>  $summary
     * @param  list<string>  $problems
     * @return array<string, mixed>
     */
    private function blocked(array $summary, array $problems): array
    {
        $summary['status'] = 'blocked';
        $summary['problems'] = $problems;

        return $summary;
    }
}
