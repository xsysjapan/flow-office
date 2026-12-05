<?php

namespace App\Domain\EventSourcing\Rebuild;

use App\Domain\SpecialLeave\Events\SpecialLeaveTypeCreated;
use Carbon\CarbonImmutable;
use RuntimeException;
use Spatie\EventSourcing\Enums\MetaData;
use Spatie\EventSourcing\EventSerializers\EventSerializer;

/**
 * 特別休暇の種別の移行の計画(読み取りのみ。何も書かない)(変更セット 20261129-special-leave-type-events 論点3)。
 *
 * - 旧い行(イベントの無い種別の行)1件 → `special_leave_type.created` を1件作る。集約IDは uuid5('special-leave-type:<旧ID>')。
 *   発生時刻は min(行の created_at, その種別を参照する最古のイベントの時刻)(参照より前に置く)。
 * - 旧い連番の参照(種別IDを持つイベントの数字)は、`SpecialLeaveTypeReferences` の位置で読み替える(migrator が書く)。
 * - 対応表に無い数字の参照(孤児)があれば中止し、件数と箇所を報告する(黙って残さない)。
 * - `expected`: 移行の後の表の内容の期待値(移行の前の内容を読み替えたもの。`preserved` の表は読み替えない)。検証に使う。
 */
class SpecialLeaveTypeBackfillPlanner
{
    /**
     * @param  list<string>  $preserved  作り直さず保持する表
     * @return array{events: list<array<string, mixed>>, map: array<string, string>, mapping: list<array<string, mixed>>, counts: array<string, int>, expected: array<string, list<string>>}
     */
    public function plan(array $preserved = []): array
    {
        $detector = new LegacySpecialLeaveTypeDetector;
        $rows = $detector->legacyRows();
        $references = $detector->legacyReferences();

        $map = [];
        foreach ($rows as $row) {
            if (! SpecialLeaveTypeIds::isLegacyNumber($row->id)) {
                throw new RuntimeException("旧い連番ではない種別のIDです(移行できません): {$row->id}");
            }
            $map[(string) $row->id] = SpecialLeaveTypeIds::uuid5((string) $row->id);
        }

        // 参照の検査(孤児は中止)と、参照する最古のイベントの時刻。
        $earliest = [];
        $orphans = [];
        $referenceCount = 0;
        foreach ($references as $reference) {
            $payload = json_decode((string) $reference->event_properties, true) ?? [];
            foreach (SpecialLeaveTypeReferences::values((string) $reference->event_class, $payload) as $value) {
                if (! SpecialLeaveTypeIds::isLegacyNumber($value)) {
                    continue;
                }
                $referenceCount++;
                $key = (string) $value;
                if (! isset($map[$key])) {
                    $orphans[] = "stored_events.id={$reference->id}({$reference->event_class})の種別ID {$key}";

                    continue;
                }
                $at = $this->time($reference->created_at);
                if (! isset($earliest[$key]) || $at < $earliest[$key]) {
                    $earliest[$key] = $at;
                }
            }
        }
        if ($orphans !== []) {
            throw new RuntimeException('対応表に無い種別IDを参照するイベントがあるため中止しました(件数: '.count($orphans).'。先頭: '
                .implode('、', array_slice($orphans, 0, 10)).')。データを確かめてから再実行してください。');
        }

        $planned = [];
        $mapping = [];
        foreach ($rows as $row) {
            $key = (string) $row->id;
            $at = $this->time($row->created_at);
            if (isset($earliest[$key]) && $earliest[$key] < $at) {
                $at = $earliest[$key];
            }
            $event = new SpecialLeaveTypeCreated(
                name: (string) $row->name,
                isActive: (bool) $row->is_active,
                requiresGrant: (bool) $row->requires_grant,
            );
            // 集約ID・版・発生時刻は、メタデータ(Spatieが集約IDを読む場所)に入るように先に設定してから読む(GrantRuleBackfillPlanner::stamp と同じ)。
            $event->setAggregateRootUuid($map[$key])
                ->setAggregateRootVersion(1)
                ->setCreatedAt(CarbonImmutable::parse($at));
            $meta = $event->metaData();
            $meta[MetaData::CREATED_AT] = $at;

            $planned[] = [
                'created_at' => $at,
                'legacy_id' => $key,
                'aggregate_uuid' => $map[$key],
                'aggregate_version' => 1,
                'event_class' => SpecialLeaveTypeIds::CREATED,
                'event_properties' => app(EventSerializer::class)->serialize($event),
                'meta' => $meta,
            ];
            $mapping[] = ['kind' => '特別休暇の種別', 'old' => $key, 'new' => $map[$key], 'name' => (string) $row->name];
        }
        usort($planned, fn (array $a, array $b) => [$a['created_at'], $a['legacy_id']] <=> [$b['created_at'], $b['legacy_id']]);

        $expected = SpecialLeaveTypeSignatures::capture($map, $preserved);

        return [
            'events' => $planned,
            'map' => $map,
            'mapping' => $mapping,
            'counts' => ['types' => count($rows), 'references' => $referenceCount],
            'expected' => $expected,
        ];
    }

    private function time(mixed $value): string
    {
        return CarbonImmutable::parse((string) $value)->format('Y-m-d H:i:s');
    }
}
