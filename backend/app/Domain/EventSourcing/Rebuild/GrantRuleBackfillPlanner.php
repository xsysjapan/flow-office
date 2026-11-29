<?php

namespace App\Domain\EventSourcing\Rebuild;

use App\Domain\PaidLeaveSchedule\Aggregates\PaidLeaveGrantPolicyAggregate;
use App\Domain\PaidLeaveSchedule\Aggregates\PaidLeaveProportionalGrantPolicyAggregate;
use App\Domain\PaidLeaveSchedule\Events\PaidLeaveGrantPolicyVersionPublished;
use App\Domain\PaidLeaveSchedule\Events\PaidLeaveGrantRuleCreated;
use App\Domain\PaidLeaveSchedule\Events\PaidLeaveProportionalGrantPolicyVersionPublished;
use App\Domain\SpecialLeave\Events\SpecialLeaveGrantRuleCreated;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use Spatie\EventSourcing\Enums\MetaData;
use Spatie\EventSourcing\EventSerializers\EventSerializer;
use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

/**
 * 旧形式の付与ルール・付与表の行から、作成・版の公開のイベントを作る計画(読み取りのみ。何も書かない)
 * (docs/changesets/20261128-grant-rules-events 論点3b)。
 *
 * - 有給のルール・特別休暇のルール: 1行=1集約。集約IDは uuid5(NAMESPACE_URL, '<種別>:<旧ID>')。作成のイベント1件(段は全件)。
 *   更新の履歴は残っていないため、今の内容を作成時点の内容として記録する(過去の事実が決められない部分)。
 * - 有給の法定の付与表(通常・比例): 版ごとに1件の版の公開のイベント。集約IDは表ごとの固定のuuid5(集約クラスの`aggregateId()`)。
 * - 作成時刻(イベントの発生時刻): ルールは行の`created_at`、版は版の行のうち最も早い`created_at`。
 * - 作る順: 発生時刻の順(同じ時刻は種別・旧IDの順)。集約のバージョンは、この順で1から連番にする。
 * - `expected`: 移行の後の内容の期待値(移行の前の内容を、旧ID→uuid5で読み替えたもの)。検証に使う。
 */
class GrantRuleBackfillPlanner
{
    public const PAID_RULE_NAMESPACE = 'paid-leave-grant-rule';

    public const SPECIAL_RULE_NAMESPACE = 'special-leave-grant-rule';

    public static function paidRuleId(string $oldId): string
    {
        return Uuid::uuid5(Uuid::NAMESPACE_URL, self::PAID_RULE_NAMESPACE.':'.$oldId)->toString();
    }

    public static function specialRuleId(string $oldId): string
    {
        return Uuid::uuid5(Uuid::NAMESPACE_URL, self::SPECIAL_RULE_NAMESPACE.':'.$oldId)->toString();
    }

    /**
     * 旧い行の並びを、新しいイベントの発生時刻で挿入する位置の計算(読み取りのみ・純粋な関数)。
     *
     * 既存のイベント(id順)の間に、新しいイベントを発生時刻の順に入れる。新しいイベントは、自分より後の時刻の既存イベントの前に入る
     * (同じ時刻の既存イベントの後)。既存のイベントの相対の順は変えない。
     *
     * @param  list<array{id: int, created_at: string}>  $oldRows  stored_events の行(id順。created_at は 'Y-m-d H:i:s')
     * @param  list<string>  $newCreatedAt  新しいイベントの発生時刻('Y-m-d H:i:s')。発生順(昇順)に並べたもの
     * @return array{targets: array<int, int>, new: list<int>, total: int} targets は 旧id => 新id、new は新しいイベントの新id(入力と同じ順)、total は全件
     */
    public static function place(array $oldRows, array $newCreatedAt): array
    {
        $targets = [];
        $new = [];
        $next = 1;
        $p = 0;
        $count = count($newCreatedAt);
        foreach ($oldRows as $row) {
            while ($p < $count && $newCreatedAt[$p] < $row['created_at']) {
                $new[$p] = $next++;
                $p++;
            }
            $targets[(int) $row['id']] = $next++;
        }
        while ($p < $count) {
            $new[$p] = $next++;
            $p++;
        }

        return ['targets' => $targets, 'new' => $new, 'total' => $next - 1];
    }

    /**
     * @return array{events: list<array<string, mixed>>, mapping: list<array<string, mixed>>, counts: array<string, int>, expected: array<string, list<string>>}
     *                                                                                                                                                           events: 発生順に並べた、書く行(event_class・aggregate_uuid・aggregate_version・created_at・event_properties・meta)
     */
    /** 今の計画の特別休暇の種別の対応表(null なら`SpecialLeaveTypeIds::resolve`で読み替える)。`plan()` が設定する。 */
    private ?array $typeMap = null;

    /** @param  ?array<string, string>  $typeMap  特別休暇の種別の旧ID => uuid5(リリース移行で種別の計画と一緒に使う。nullなら`SpecialLeaveTypeIds::resolve`) */
    public function plan(?array $typeMap = null): array
    {
        $this->typeMap = $typeMap;
        $detector = new LegacyGrantRuleDetector;
        $paidRules = $detector->legacyPaidRules();
        $specialRules = $detector->legacySpecialRules();
        $policyGroups = $this->groupPolicyRows($detector->legacyPolicyRows());
        $proportionalGroups = $this->groupPolicyRows($detector->legacyProportionalPolicyRows());

        $paidMap = [];
        foreach ($paidRules as $rule) {
            $paidMap[(string) $rule->id] = self::paidRuleId((string) $rule->id);
        }
        $specialMap = [];
        foreach ($specialRules as $rule) {
            $specialMap[(string) $rule->id] = self::specialRuleId((string) $rule->id);
        }

        // 移行の前の内容(旧IDを新しいIDに読み替えたもの)。
        $expected = GrantRuleSignatures::capture($paidMap, $specialMap, $typeMap);

        $planned = [];
        $seq = 0;
        $mapping = [];
        foreach ($paidRules as $rule) {
            $steps = DB::table('paid_leave_grant_rule_steps')->where('rule_id', $rule->id)->orderBy('id')->get()->map(fn ($step) => [
                'grant_category' => (string) $step->grant_category,
                'continuous_service_months' => (int) $step->continuous_service_months,
                'grant_days' => (int) $step->grant_days,
            ])->all();
            $planned[] = ['seq' => $seq++, 'created_at' => $this->time($rule->created_at), 'aggregate_uuid' => $paidMap[(string) $rule->id], 'event' => $this->paidRuleEvent($rule, $steps, $paidMap[(string) $rule->id])];
            $mapping[] = ['kind' => '有給の付与ルール', 'old' => (string) $rule->id, 'new' => $paidMap[(string) $rule->id], 'name' => (string) $rule->name];
        }
        foreach ($specialRules as $rule) {
            $steps = DB::table('special_leave_grant_rule_steps')->where('rule_id', $rule->id)->orderBy('id')->get()->map(fn ($step) => [
                'continuous_service_months' => (int) $step->continuous_service_months,
                'grant_days' => (int) $step->grant_days,
            ])->all();
            $planned[] = ['seq' => $seq++, 'created_at' => $this->time($rule->created_at), 'aggregate_uuid' => $specialMap[(string) $rule->id], 'event' => $this->specialRuleEvent($rule, $steps, $specialMap[(string) $rule->id])];
            $mapping[] = ['kind' => '特別休暇の付与ルール', 'old' => (string) $rule->id, 'new' => $specialMap[(string) $rule->id], 'name' => (string) $rule->name];
        }
        foreach ($policyGroups as $version => $group) {
            $planned[] = ['seq' => $seq++, 'created_at' => $group['created_at'], 'aggregate_uuid' => PaidLeaveGrantPolicyAggregate::aggregateId(), 'event' => $this->policyEvent($version, $group)];
            $mapping[] = ['kind' => '有給の法定の付与表(通常)', 'old' => $version, 'new' => PaidLeaveGrantPolicyAggregate::aggregateId(), 'name' => count($group['rows']).'行'];
        }
        foreach ($proportionalGroups as $version => $group) {
            $planned[] = ['seq' => $seq++, 'created_at' => $group['created_at'], 'aggregate_uuid' => PaidLeaveProportionalGrantPolicyAggregate::aggregateId(), 'event' => $this->proportionalPolicyEvent($version, $group)];
            $mapping[] = ['kind' => '有給の法定の付与表(比例)', 'old' => $version, 'new' => PaidLeaveProportionalGrantPolicyAggregate::aggregateId(), 'name' => count($group['rows']).'行'];
        }

        usort($planned, fn (array $a, array $b) => [$a['created_at'], $a['seq']] <=> [$b['created_at'], $b['seq']]);

        // 集約ごとのバージョンは、発生順に連番。既にその集約のイベントがあれば(表の版の公開が既に記録されている環境)、その最大の版の次から振る
        // (`stored_events` は (aggregate_uuid, aggregate_version) が一意。1から振ると既存の版と衝突する)。
        $versions = [];
        foreach (array_unique(array_column($planned, 'aggregate_uuid')) as $aggregate) {
            $versions[$aggregate] = (int) DB::table('stored_events')->where('aggregate_uuid', $aggregate)->max('aggregate_version');
        }
        $events = [];
        foreach ($planned as $item) {
            $aggregate = $item['aggregate_uuid'];
            $versions[$aggregate] = ($versions[$aggregate] ?? 0) + 1;
            $events[] = $this->stamp($item['event'], $aggregate, $versions[$aggregate], $item['created_at']);
        }

        return [
            'events' => $events,
            'mapping' => $mapping,
            'counts' => [
                'paid_rules' => count($paidRules),
                'special_rules' => count($specialRules),
                'policy_versions' => count($policyGroups),
                'proportional_policy_versions' => count($proportionalGroups),
            ],
            'expected' => $expected,
        ];
    }

    /**
     * 有給のルールの作成のイベント(テストで差し替えて、検証の失敗を確かめるための口)。
     *
     * @param  list<array{grant_category: string, continuous_service_months: int, grant_days: int}>  $steps
     */
    protected function paidRuleEvent(object $rule, array $steps, string $ruleId): ShouldBeStored
    {
        return new PaidLeaveGrantRuleCreated(
            ruleId: $ruleId,
            name: (string) $rule->name,
            workStyleId: $rule->work_style_id === null ? null : (string) $rule->work_style_id,
            minAttendanceRate: (int) $rule->min_attendance_rate,
            firstGrantAfterMonths: (int) $rule->first_grant_after_months,
            grantCycleMonths: (int) $rule->grant_cycle_months,
            grantCycleType: (string) $rule->grant_cycle_type,
            isActive: (bool) $rule->is_active,
            steps: $steps,
        );
    }

    /** 種別の旧IDを、移行の後の形へ読み替える(対応表があればそれ、無ければ今のDBの移行済みの状態で読み替える)。 */
    private function typeIdOf(string $id): string
    {
        return $this->typeMap === null ? SpecialLeaveTypeIds::resolve($id) : ($this->typeMap[$id] ?? $id);
    }

    /**
     * 特別休暇のルールの作成のイベント(旧い行には作成者の記録が無いため、作成者は空)。
     *
     * @param  list<array{continuous_service_months: int, grant_days: int}>  $steps
     */
    protected function specialRuleEvent(object $rule, array $steps, string $ruleId): ShouldBeStored
    {
        return new SpecialLeaveGrantRuleCreated(
            specialLeaveTypeId: $this->typeIdOf((string) $rule->special_leave_type_id),
            name: (string) $rule->name,
            workStyleId: $rule->work_style_id === null ? null : (string) $rule->work_style_id,
            minAttendanceRate: (int) $rule->min_attendance_rate,
            firstGrantAfterMonths: (int) $rule->first_grant_after_months,
            grantCycleMonths: (int) $rule->grant_cycle_months,
            expiresAfterMonths: $rule->expires_after_months === null ? null : (int) $rule->expires_after_months,
            isActive: (bool) $rule->is_active,
            steps: $steps,
            actorUserId: null,
        );
    }

    /** @param  array{rows: list<object>, effective_from: ?string, is_active: bool, created_at: string}  $group */
    protected function policyEvent(string $version, array $group): ShouldBeStored
    {
        return new PaidLeaveGrantPolicyVersionPublished(
            version: $version,
            effectiveFrom: $group['effective_from'],
            isActive: $group['is_active'],
            rows: array_map(fn (object $row) => [
                'continuous_service_months' => (int) $row->continuous_service_months,
                'grant_days' => (float) $row->grant_days,
            ], $group['rows']),
        );
    }

    /** @param  array{rows: list<object>, effective_from: ?string, is_active: bool, created_at: string}  $group */
    protected function proportionalPolicyEvent(string $version, array $group): ShouldBeStored
    {
        return new PaidLeaveProportionalGrantPolicyVersionPublished(
            version: $version,
            effectiveFrom: $group['effective_from'],
            isActive: $group['is_active'],
            rows: array_map(fn (object $row) => [
                'weekly_scheduled_days_category' => (string) $row->weekly_scheduled_days_category,
                'continuous_service_months' => (int) $row->continuous_service_months,
                'grant_days' => (float) $row->grant_days,
            ], $group['rows']),
        );
    }

    /**
     * 版ごとにまとめる(行は元のid順)。版の発生時刻は行のうち最も早い作成時刻、効力の開始日と有効かどうかは版の最初の行の値。
     *
     * @param  list<object>  $rows
     * @return array<string, array{rows: list<object>, effective_from: ?string, is_active: bool, created_at: string}>
     */
    private function groupPolicyRows(array $rows): array
    {
        $groups = [];
        foreach ($rows as $row) {
            $version = (string) $row->version;
            $time = $this->time($row->created_at);
            if (! isset($groups[$version])) {
                $groups[$version] = [
                    'rows' => [],
                    'effective_from' => $row->effective_from === null ? null : substr((string) $row->effective_from, 0, 10),
                    'is_active' => (bool) $row->is_active,
                    'created_at' => $time,
                ];
            }
            $groups[$version]['rows'][] = $row;
            $groups[$version]['created_at'] = min($groups[$version]['created_at'], $time);
        }

        return $groups;
    }

    /**
     * 発生時刻・集約・バージョンを入れ、書く行の形にする(Spatieの保存と同じ: イベントの本体は同じシリアライザ、メタデータは発生時刻の文字列)。
     *
     * @return array<string, mixed>
     */
    private function stamp(ShouldBeStored $event, string $aggregateUuid, int $version, string $createdAt): array
    {
        $alias = array_search(get_class($event), config('event-sourcing.event_class_map'), true);
        if ($alias === false) {
            throw new RuntimeException('event_class_map に無いイベントです: '.get_class($event));
        }

        $event->setAggregateRootUuid($aggregateUuid)
            ->setAggregateRootVersion($version)
            ->setCreatedAt(CarbonImmutable::parse($createdAt));
        $meta = $event->metaData();
        $meta[MetaData::CREATED_AT] = $createdAt;

        return [
            'aggregate_uuid' => $aggregateUuid,
            'aggregate_version' => $version,
            'event_class' => (string) $alias,
            'event_properties' => app(EventSerializer::class)->serialize(clone $event),
            'meta' => $meta,
            'created_at' => $createdAt,
        ];
    }

    private function time(mixed $value): string
    {
        return CarbonImmutable::parse((string) $value)->format('Y-m-d H:i:s');
    }
}
