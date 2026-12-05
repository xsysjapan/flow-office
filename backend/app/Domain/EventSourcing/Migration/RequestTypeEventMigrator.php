<?php

namespace App\Domain\EventSourcing\Migration;

use App\Domain\EventSourcing\Correction\StoredEventCorrectionPlan;
use App\Domain\EventSourcing\Correction\StoredEventCorrector;
use App\Domain\EventSourcing\Correction\StoredEventRewrite;
use App\Domain\EventSourcing\Rebuild\ReadModelRebuilder;
use App\Domain\Workflow\Aggregates\RequestTypeAggregate;
use App\Domain\Workflow\Projectors\RequestTypeProjector;
use App\Domain\Workflow\Support\RequestTypeIds;
use App\Models\RequestType;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Spatie\EventSourcing\Projectionist;
use Throwable;

/**
 * 申請種別(request_types)を、イベントから作る状態へ移す(変更セット 20261205-request-type-events 論点2・3)。
 * 一回限りの移行で、本番の実行の記録(docs/27-release-runbook.md 3.16)の後に、この移行と保護の検査(ReadModelRebuilder)とともに削除する。
 *
 * 手順(`migrate`):
 * 1. 計画(読み取りのみ): request_types の全行と、過去の workflow_request.drafted の requestTypeId を調べる。
 *    次のものは推測で補わず、問題として報告して止める(何も書かない): code の欠落・重複、IDが整数でも
 *    RequestTypeIds::uuid(code) でもない行、request_types に無い整数の requestTypeId、過去イベントの requestTypeCode と
 *    現在の code の食い違い。試し実行はここまで(何も書き換えない)。
 * 2. 本実行: (a) 過去の drafted の requestTypeId(整数)を、request_types の「旧ID→code→RequestTypeIds::uuid(code)」で UUID に
 *    書き換える(StoredEventCorrector の REWRITE。バックアップ表を作る。MySQLではDDLが暗黙コミットされるためトランザクションの外)。
 *    (b) 1トランザクション: 作成イベントの無い行に request_type.created を RequestTypeAggregate 経由で末尾に追記し(過去への
 *    挿入はできないが、WorkflowRequestProjector は request_types を読まず再生の順序に依存しない)、ReadModelRebuilder で
 *    作り直し、移行前後の内容(id・日時以外)と workflow_requests.request_type_id の対応を検証する(合わなければ(b)を全て戻す)。
 *    (a)は(b)より前に確定するが、再実行しても同じ結果になる(補正ログで済みの行は触らず、作成済みの行は追記しない)。
 *    追記の間だけ RequestTypeProjector を外す(作り直しの前の旧い行と code が衝突するため。作り直しでは全て再生される)。
 */
final class RequestTypeEventMigrator
{
    public const CORRECTION_KEY = 'request-type-ids-20261205';

    public const BACKUP_PREFIX = 'stored_events_backup_reqtypes_';

    /** 検証で比べる列(id・日時は比べない。作成日時は作成イベントの発生時刻になる)。 */
    private const COMPARED_COLUMNS = [
        'code', 'name', 'description', 'form_schema', 'requires_attachment', 'attachment_max_size_kb',
        'attachment_allowed_extensions', 'eligible_role_codes', 'requires_backoffice_task', 'backoffice_task_type',
        'backoffice_department', 'allowed_status_transitions', 'is_active',
    ];

    private ?string $backupTable = null;

    public function __construct(
        private readonly ReadModelRebuilder $rebuilder,
        private readonly StoredEventCorrector $corrector,
    ) {}

    public function backupTable(): ?string
    {
        return $this->backupTable;
    }

    /**
     * @return array<string, mixed> 要約。status は blocked(問題あり。何も書いていない)・nothing(対象なし)・done
     */
    public function migrate(bool $dryRun, float $startedAt): array
    {
        $this->backupTable = null;
        $plan = $this->plan();
        ReadModelRebuilder::heartbeat();

        $nothing = $plan['problems'] === [] && $plan['create_codes'] === [] && $plan['rewrites'] === [] && ! $plan['has_legacy_ids'];
        $summary = [
            'status' => $plan['problems'] !== [] ? 'blocked' : ($nothing ? 'nothing' : 'done'),
            'dry_run' => $dryRun,
            'problems' => $plan['problems'],
            'counts' => [
                'request_type_rows' => $plan['row_count'],
                'created_events' => count($plan['create_codes']),
                'rewrites' => count($plan['rewrites']),
            ],
            'mapping' => $plan['mapping'],
            'backup_table' => null,
            'tables' => [],
            'changed_tables' => 0,
        ];
        if ($summary['status'] !== 'done' || $dryRun) {
            return $summary;
        }

        $before = $this->snapshot();

        if ($plan['rewrites'] !== []) {
            $this->backupTable = self::BACKUP_PREFIX.now()->format('YmdHis');
            $summary['backup_table'] = $this->backupTable;
            $this->corrector->apply(
                new StoredEventCorrectionPlan(self::CORRECTION_KEY, '過去の workflow_request.drafted の requestTypeId(整数)を申請種別のUUID(uuid5(code))へ書き換える', $plan['rewrites']),
                $this->backupTable,
            );
            ReadModelRebuilder::heartbeat();
        }

        $projectionist = app(Projectionist::class);
        $projector = $projectionist->getProjector(RequestTypeProjector::class)
            ?? throw new RuntimeException('RequestTypeProjector が登録されていません。');

        Schema::disableForeignKeyConstraints();
        $level = DB::transactionLevel();
        try {
            DB::beginTransaction();

            $this->appendCreatedEvents($plan['create_codes'], $projectionist, $projector);
            ReadModelRebuilder::heartbeat();

            $readModels = $this->rebuilder->rebuild(false, $startedAt);
            $summary['tables'] = $readModels['tables'];
            $summary['changed_tables'] = $readModels['changed_tables'];

            $this->verify($before, $plan['legacy_map']);

            DB::commit();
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
     * 読み取りのみ。問題があれば problems に積む(その場合、呼び出し側は何も書かない)。
     *
     * @return array{problems: list<string>, row_count: int, create_codes: list<string>, rewrites: list<StoredEventRewrite>, mapping: list<array{old: string, code: string, uuid: string}>, legacy_map: array<string, string>, has_legacy_ids: bool}
     */
    private function plan(): array
    {
        $problems = [];
        $rows = DB::table('request_types')->orderBy('id')->get(['id', 'code']);

        $codes = [];
        $legacyMap = [];
        $mapping = [];
        $hasLegacyIds = false;
        foreach ($rows as $row) {
            $id = (string) $row->id;
            $code = $row->code === null ? '' : (string) $row->code;
            if (trim($code) === '') {
                $problems[] = "request_types.id={$id} の code が空です。";

                continue;
            }
            if (isset($codes[$code])) {
                $problems[] = "request_types の code が重複しています: {$code}(id={$codes[$code]} と id={$id})";

                continue;
            }
            $codes[$code] = $id;

            if (self::isLegacyNumber($id)) {
                $hasLegacyIds = true;
                $legacyMap[$id] = $code;
                $mapping[] = ['old' => $id, 'code' => $code, 'uuid' => RequestTypeIds::uuid($code)];
            } elseif ($id !== RequestTypeIds::uuid($code)) {
                $problems[] = "request_types.id={$id}(code={$code})は整数でも uuid5(code) でもありません。";
            }
        }

        $created = DB::table('stored_events')->where('event_class', 'request_type.created')->pluck('aggregate_uuid')->all();
        $created = array_fill_keys(array_map('strval', $created), true);
        $createCodes = [];
        foreach ($codes as $code => $id) {
            if (! isset($created[RequestTypeIds::uuid($code)])) {
                $createCodes[] = $code;
            }
        }

        $rewrites = [];
        DB::table('stored_events')
            ->where('event_class', 'workflow_request.drafted')
            ->orderBy('id')
            ->select(['id', 'event_properties'])
            ->chunkById(500, function ($events) use ($legacyMap, &$problems, &$rewrites): void {
                foreach ($events as $event) {
                    $properties = json_decode((string) $event->event_properties, true);
                    if (! is_array($properties)) {
                        $problems[] = "stored_events.id={$event->id} の payload を読めません。";

                        continue;
                    }
                    $typeId = $properties['requestTypeId'] ?? null;
                    if ($typeId === null || ! self::isLegacyNumber($typeId)) {
                        continue;
                    }
                    $key = (string) $typeId;
                    if (! isset($legacyMap[$key])) {
                        $problems[] = "stored_events.id={$event->id} の requestTypeId={$key} が request_types にありません。";

                        continue;
                    }
                    $code = $legacyMap[$key];
                    $eventCode = $properties['requestTypeCode'] ?? null;
                    if ($eventCode !== null && $eventCode !== $code) {
                        $problems[] = "stored_events.id={$event->id} の requestTypeCode={$eventCode} が現在の code={$code}(requestTypeId={$key})と食い違います。";

                        continue;
                    }
                    $properties['requestTypeId'] = RequestTypeIds::uuid($code);
                    $rewrites[] = StoredEventRewrite::rewrite((int) $event->id, $properties);
                }
            });

        return [
            'problems' => $problems,
            'row_count' => count($rows),
            'create_codes' => $createCodes,
            'rewrites' => $problems === [] ? $rewrites : [],
            'mapping' => $mapping,
            'legacy_map' => $legacyMap,
            'has_legacy_ids' => $hasLegacyIds,
        ];
    }

    /**
     * 作成イベントの無い行に request_type.created を追記する(RequestTypeAggregate 経由)。追記の間だけ Projector を外す。
     *
     * @param  list<string>  $codes
     */
    private function appendCreatedEvents(array $codes, Projectionist $projectionist, RequestTypeProjector $projector): void
    {
        $rows = RequestType::query()->whereIn('code', $codes)->orderBy('id')->get();

        $projectionist->removeProjector(RequestTypeProjector::class);
        try {
            foreach ($rows as $row) {
                RequestTypeAggregate::retrieve(RequestTypeIds::uuid($row->code))->recordCreated(
                    code: $row->code,
                    name: $row->name,
                    description: $row->description,
                    formSchema: $row->form_schema ?? [],
                    requiresAttachment: (bool) $row->requires_attachment,
                    attachmentMaxSizeKb: $row->attachment_max_size_kb !== null ? (int) $row->attachment_max_size_kb : null,
                    attachmentAllowedExtensions: $row->attachment_allowed_extensions,
                    eligibleRoleCodes: $row->eligible_role_codes,
                    requiresBackofficeTask: (bool) $row->requires_backoffice_task,
                    backofficeTaskType: $row->backoffice_task_type,
                    backofficeDepartment: $row->backoffice_department,
                    allowedStatusTransitions: $row->allowed_status_transitions,
                    isActive: (bool) $row->is_active,
                )->persist();
            }
        } finally {
            $projectionist->addProjector($projector);
        }
    }

    /**
     * 移行前の状態(内容と workflow_requests の対応)。
     *
     * @return array{types: array<string, array<string, mixed>>, requests: array<string, ?string>}
     */
    private function snapshot(): array
    {
        $types = [];
        foreach (RequestType::query()->orderBy('code')->get() as $type) {
            $types[$type->code] = $type->only(self::COMPARED_COLUMNS);
        }

        return [
            'types' => $types,
            'requests' => DB::table('workflow_requests')->pluck('request_type_id', 'id')
                ->map(fn ($value) => $value === null ? null : (string) $value)->all(),
        ];
    }

    /**
     * 作り直しの結果を、移行前と比べる(合わなければ例外=全て戻す)。
     *
     * @param  array{types: array<string, array<string, mixed>>, requests: array<string, ?string>}  $before
     * @param  array<string, string>  $legacyMap  旧ID => code
     */
    private function verify(array $before, array $legacyMap): void
    {
        $after = $this->snapshot();

        if ($after['types'] !== $before['types']) {
            throw new RuntimeException('作り直しの後の request_types の内容が移行の前と一致しません(検証に失敗)。');
        }
        foreach (RequestType::query()->get(['id', 'code']) as $type) {
            if ((string) $type->id !== RequestTypeIds::uuid($type->code)) {
                throw new RuntimeException("request_types.code={$type->code} の id が uuid5(code) ではありません(検証に失敗)。");
            }
        }

        foreach ($before['requests'] as $requestId => $typeId) {
            $expected = $typeId !== null && self::isLegacyNumber($typeId)
                ? RequestTypeIds::uuid($legacyMap[$typeId] ?? throw new RuntimeException("workflow_requests.id={$requestId} の request_type_id={$typeId} が対応表にありません(検証に失敗)。"))
                : $typeId;
            if (! array_key_exists($requestId, $after['requests']) || $after['requests'][$requestId] !== $expected) {
                throw new RuntimeException("workflow_requests.id={$requestId} の request_type_id が期待と一致しません(移行前 ".var_export($typeId, true).'、期待 '.var_export($expected, true).'、作り直し後 '.var_export($after['requests'][$requestId] ?? null, true).')(検証に失敗)。');
            }
        }
        if (count($after['requests']) !== count($before['requests'])) {
            throw new RuntimeException('作り直しの後の workflow_requests の件数が移行の前と一致しません(検証に失敗)。');
        }
    }

    public static function isLegacyNumber(mixed $value): bool
    {
        return is_int($value) || (is_string($value) && preg_match('/\A\d+\z/', $value) === 1);
    }
}
