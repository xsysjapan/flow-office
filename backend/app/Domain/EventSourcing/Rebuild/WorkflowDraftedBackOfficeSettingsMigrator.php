<?php

namespace App\Domain\EventSourcing\Rebuild;

use App\Domain\EventSourcing\Correction\StoredEventCorrector;
use App\Domain\EventSourcing\Correction\StoredEventRewrite;
use App\Domain\Workflow\Support\BackOfficeTaskSettingsSnapshot;
use App\Models\RequestType;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/**
 * 旧い Drafted の本体に、申請時点のバックオフィスの設定を足し、ReadModelを作り直して検証する
 * (docs/changesets/20261129-workflow-link-tables 論点3・4。`data-correction`の「部分的な書き換え」+「ReadModelの作り直し」を1つのトランザクションで行う)。
 *
 * 手順(本実行・試し実行とも同じ。試し実行は最後にロールバックする):
 * 1. 計画(読み取りのみ): 旧い Drafted と、足す値(移行の時点の申請種別マスタ)。対象が無ければ何もしない(冪等)。
 * 2. 本実行なら、トランザクションの前に Drafted のバックアップ表を作る。
 * 3. トランザクション: 各行の本体を書き換える(id・版・順序・発生時刻・他の項目は変えない)→ 補正ログ(stored_event_corrections。修正前の本体)→
 *    `ReadModelRebuilder::rebuild`(移行の中からだけ、旧い Drafted の拒否を外す)→ 検証。
 * 4. 検証が合えばコミット(試し実行はロールバック)。合わなければ全て戻す(バックアップ表は残る)。
 *
 * 検証: (1) 旧い行が0件 (2) 変わったのはバックオフィスの設定の表だけ (3) 表の内容が、作り直した後の起票イベントの値から期待される内容と一致する
 * (requiresTask=true の申請だけ行がある) (4) 表の申請が workflow_requests にあり、申請種別がある・題名が一致する。
 *
 * トランザクションの中ではDDL・TRUNCATEを発行しない(MySQLの暗黙コミット)。
 */
final class WorkflowDraftedBackOfficeSettingsMigrator
{
    public const BACKUP_PREFIX = 'stored_events_backup_wfdrafted_';

    public const CORRECTION_KEY = 'workflow_drafted_backoffice_settings';

    public const TABLE = 'backoffice_workflow_task_settings';

    private ?string $backupTable = null;

    public function __construct(
        private readonly WorkflowDraftedBackOfficeSettingsPlanner $planner,
        private readonly ReadModelRebuilder $rebuilder,
        private readonly EventStoreRebuildWriter $writer,
    ) {}

    /** 直近の migrate() で作ったバックアップ表の名前(作っていなければnull)。 */
    public function backupTable(): ?string
    {
        return $this->backupTable;
    }

    /**
     * @return array<string, mixed> 要約。status は nothing(対象なし)か done
     */
    public function migrate(bool $dryRun, float $startedAt): array
    {
        $this->backupTable = null;
        $this->assertNoSnapshots();

        $plan = $this->planner->plan();
        ReadModelRebuilder::heartbeat();

        $summary = [
            'status' => $plan['events'] === [] ? 'nothing' : 'done',
            'dry_run' => $dryRun,
            'event_count' => count($plan['events']),
            'mapping' => array_map(fn (array $event) => [
                'id' => $event['id'],
                'aggregate_uuid' => $event['aggregate_uuid'],
                'request_type' => $event['request_type'],
                'requires_task' => $event['requires_task'],
                'task_type' => $event['task_type'],
            ], $plan['events']),
            'backup_table' => null,
            'tables' => [],
            'changed_tables' => 0,
            'changed_table_names' => [],
            'backoffice_rows' => 0,
        ];
        if ($plan['events'] === []) {
            return $summary;
        }

        if (! $dryRun) {
            $this->createBackup();
            $summary['backup_table'] = $this->backupTable;
            ReadModelRebuilder::heartbeat();
        }

        $limitSeconds = (int) config('read_model_rebuild.time_limit_minutes', 180) * 60;
        // SQLiteではトランザクションの中で外部キーの検査を切れないため、先に切る(ReadModelRebuilder と同じ)。
        Schema::disableForeignKeyConstraints();
        $level = DB::transactionLevel();
        try {
            DB::beginTransaction();

            $this->rewrite($plan);
            ReadModelRebuilder::heartbeat();
            $this->rebuilder->assertWithinTimeLimit($startedAt, $limitSeconds);

            // 旧い行は作り直すまで残るため、作り直しの拒否はこの移行だけ外す(イベントを書いたあとの作り直し)。
            $readModels = $this->rebuilder->rebuild(false, $startedAt, false, true);
            $summary['tables'] = $readModels['tables'];
            $summary['changed_tables'] = $readModels['changed_tables'];
            $changed = array_values(array_map(
                fn (array $row) => $row['table'],
                array_filter($readModels['tables'], fn (array $row) => $row['changed']),
            ));
            $summary['changed_table_names'] = $changed;

            $summary['backoffice_rows'] = $this->verify($plan, $changed);

            if ($dryRun) {
                DB::rollBack();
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

        return $summary;
    }

    /**
     * 計画のイベントの本体を書き換え、補正ログへ修正前の本体を残す(トランザクションの中で呼ぶ)。
     *
     * @param  array{events: list<array<string, mixed>>}  $plan
     */
    private function rewrite(array $plan): void
    {
        foreach ($plan['events'] as $event) {
            $id = (int) $event['id'];
            $current = DB::table('stored_events')->where('id', $id)->lockForUpdate()->first();
            if ($current === null || (string) $current->event_properties !== $event['raw']) {
                throw new RuntimeException("stored_events.id={$id} が試し実行の後に変更されました。");
            }

            $afterJson = json_encode($event['after'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            DB::table('stored_events')->where('id', $id)->update(['event_properties' => $afterJson]);

            DB::table(StoredEventCorrector::LOG_TABLE)->insert([
                'correction_key' => self::CORRECTION_KEY,
                'stored_event_id' => $id,
                'operation' => StoredEventRewrite::REWRITE,
                'aggregate_uuid' => $current->aggregate_uuid,
                'aggregate_version' => $current->aggregate_version,
                'event_class' => $current->event_class,
                'before_event_properties' => $current->event_properties,
                'after_event_properties' => $afterJson,
                // 試し実行(ロールバックする)では、バックアップ表が無いので目印の名前を入れる(列は必須。行は残らない)。
                'backup_table' => $this->backupTable ?? '(試し実行)',
                'applied_at' => now(),
            ]);
        }
    }

    /**
     * 検証(トランザクションの中で、作り直した後に呼ぶ)。合わなければ例外。
     *
     * 計画のイベントは、移行の時点の申請種別マスタを読み直した値と一致していること(書き込んだ値が、マスタの値と違えば止まる)。
     *
     * @param  array{events: list<array<string, mixed>>}  $plan
     * @param  list<string>  $changed  作り直しで内容が変わったテーブル
     * @return int 表の行数(期待どおりの件数)
     */
    private function verify(array $plan, array $changed): int
    {
        // (2) 変わったのはバックオフィスの設定の表だけ
        $unexpected = array_values(array_diff($changed, [self::TABLE]));
        if ($unexpected !== []) {
            throw new RuntimeException('バックオフィスの設定以外のテーブルが変わりました(検証に失敗): '.implode(', ', $unexpected));
        }

        // (1) 旧い行が残っていない
        $remaining = (new LegacyWorkflowDraftedDetector)->count();
        if ($remaining !== 0) {
            throw new RuntimeException("作り直しの後も申請時点の設定が無い起票イベントが{$remaining}件残っています。");
        }

        // (3) 書き込んだ値 = 移行の時点のマスタの値。表の内容 = 作り直した後の起票イベントの値から期待される内容(requiresTask=true の申請だけ)
        $expected = $this->expectedRows();
        foreach ($plan['events'] as $event) {
            $requestType = RequestType::query()->find((int) $event['request_type_id']);
            if ($requestType === null) {
                throw new RuntimeException("検証に失敗しました: 申請種別(id={$event['request_type_id']})の行が無くなりました。");
            }
            $settings = BackOfficeTaskSettingsSnapshot::fromRequestType($requestType);
            $fromMaster = $settings['requiresTask'] ? self::rowFromSettings($settings, (string) $event['before']['title']) : null;
            $written = $expected[(string) $event['aggregate_uuid']] ?? null;
            if (self::canonical($fromMaster) !== self::canonical($written)) {
                throw new RuntimeException("検証に失敗しました: 申請({$event['aggregate_uuid']})に書き込んだ設定が、移行の時点の申請種別マスタの値と一致しません。");
            }
        }

        $actual = [];
        foreach (DB::table(self::TABLE)->get() as $row) {
            $actual[(string) $row->workflow_request_id] = [
                'task_type' => (string) $row->task_type,
                'assigned_department' => $row->assigned_department,
                'request_type_name' => (string) $row->request_type_name,
                'allowed_status_transitions' => $row->allowed_status_transitions === null ? null : json_decode((string) $row->allowed_status_transitions, true),
                'title' => (string) $row->title,
            ];
        }
        if (self::canonical($actual) !== self::canonical($expected)) {
            throw new RuntimeException('検証に失敗しました: バックオフィスの設定の表が、起票イベントの値から期待される内容と一致しません'
                .'(期待 '.count($expected).' 行・実際 '.count($actual).' 行)。');
        }

        // (4) workflow_requests との突き合わせ(申請があり、申請種別があり、題名が一致する)
        $requests = DB::table('workflow_requests')
            ->whereIn('id', array_keys($expected))
            ->get(['id', 'request_type_id', 'title'])
            ->keyBy('id');
        foreach ($expected as $id => $row) {
            $request = $requests->get($id);
            if ($request === null || $request->request_type_id === null || (string) $request->title !== $row['title']) {
                throw new RuntimeException("検証に失敗しました: バックオフィスの設定(申請 {$id})が workflow_requests と一致しません。");
            }
        }

        return count($expected);
    }

    /**
     * 起票イベント(申請種別マスタを持つ)のうち requiresTask=true のものから期待される表の内容。
     *
     * @return array<string, array{task_type: string, assigned_department: ?string, request_type_name: string, allowed_status_transitions: ?array<string, mixed>, title: string}>
     */
    private function expectedRows(): array
    {
        $rows = [];
        $events = DB::table('stored_events')
            ->where('event_class', LegacyWorkflowDraftedDetector::EVENT_CLASS)
            ->orderBy('id')
            ->get(['aggregate_uuid', 'event_properties']);
        foreach ($events as $event) {
            $payload = json_decode((string) $event->event_properties, true) ?? [];
            if (($payload['requestTypeId'] ?? null) === null) {
                continue;
            }
            $settings = $payload['backofficeTaskSettings'] ?? null;
            if ($settings === null) {
                throw new RuntimeException("起票イベント({$event->aggregate_uuid})に申請時点の設定がありません。");
            }
            if (! ($settings['requiresTask'] ?? false)) {
                continue;
            }
            $rows[(string) $event->aggregate_uuid] = self::rowFromSettings($settings, (string) ($payload['title'] ?? ''));
        }

        return $rows;
    }

    /**
     * バックオフィスの設定の表の1行(申請時点の設定と題名から)。
     *
     * @param  array<string, mixed>  $settings
     * @return array{task_type: string, assigned_department: ?string, request_type_name: string, allowed_status_transitions: ?array<string, mixed>, title: string}
     */
    private static function rowFromSettings(array $settings, string $title): array
    {
        return [
            'task_type' => (string) $settings['taskType'],
            'assigned_department' => $settings['assignedDepartment'] ?? null,
            'request_type_name' => (string) $settings['requestTypeName'],
            'allowed_status_transitions' => $settings['allowedStatusTransitions'] ?? null,
            'title' => $title,
        ];
    }

    /** 連想配列を、キーの順に依らない形にする(MySQLのJSONはキーの順を正規化するため、比較の前に揃える)。 */
    public static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map(fn (mixed $item) => self::canonical($item), $value);
        }
        ksort($value);

        return array_map(fn (mixed $item) => self::canonical($item), $value);
    }

    /**
     * トランザクションの前に、起票イベントのバックアップ表を作る(MySQLのDDLは暗黙コミットされるため)。既にあれば失敗する。
     * 書き換える行(Drafted)だけを複写する。
     */
    private function createBackup(): void
    {
        $backup = self::BACKUP_PREFIX.now()->format('YmdHis');
        if (Schema::hasTable($backup)) {
            throw new RuntimeException("バックアップ表 {$backup} が既に存在します。");
        }

        if (DB::connection()->getDriverName() === 'mysql') {
            DB::statement("CREATE TABLE `{$backup}` LIKE `stored_events`");
        } else {
            // SQLiteには LIKE が無いので、作り直し用の表と同じ構造で作る。
            $this->writer->write([], $backup);
        }
        $this->backupTable = $backup;

        $columns = 'id, aggregate_uuid, aggregate_version, event_version, event_class, event_properties, meta_data, created_at';
        DB::table($backup)->insertUsing(
            explode(', ', $columns),
            DB::table('stored_events')->select(explode(', ', $columns))->where('event_class', LegacyWorkflowDraftedDetector::EVENT_CLASS),
        );
    }

    /** snapshots に行があれば止める(集約のスナップショットは書き換え後の履歴と一致しない)。 */
    private function assertNoSnapshots(): void
    {
        if (Schema::hasTable('snapshots') && DB::table('snapshots')->exists()) {
            throw new RuntimeException('snapshots テーブルに行があります(集約のスナップショットは書き換え後の履歴と一致しないため、削除してから実行してください)。');
        }
    }
}
