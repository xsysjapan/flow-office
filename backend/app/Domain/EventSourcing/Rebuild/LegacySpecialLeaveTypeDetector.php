<?php

namespace App\Domain\EventSourcing\Rebuild;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 特別休暇の種別の旧い状態が残っているかの検出器(変更セット 20261129-special-leave-type-events 論点3)。読み取りのみ。
 *
 * 件数が0でない間は保留。次のどちらかがあると保留になる。
 * 1. 旧い行: `special_leave_types` に行があるのに、その集約(行のID)の `special_leave_type.created` が無い(イベントから作れない・作り直しで消える)。
 * 2. 旧い参照: 種別IDを持つイベント(`SpecialLeaveTypeReferences`)に、数字の種別IDが残っている。
 *
 * 破壊的(作り直すと旧い行が消えて戻らない)。移行(`events:backfill-special-leave-types`)だけが、移行の作り直しで処理する。
 */
final class LegacySpecialLeaveTypeDetector implements LegacyDataDetector
{
    public const COMMAND = 'events:backfill-special-leave-types';

    /** @return list<object{id: string, name: string, is_active: bool, requires_grant: bool, created_at: string}> */
    public function legacyRows(): array
    {
        if (! Schema::hasTable('special_leave_types')) {
            return [];
        }

        return DB::table('special_leave_types')
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('stored_events')
                ->whereColumn('stored_events.aggregate_uuid', 'special_leave_types.id')
                ->where('stored_events.event_class', SpecialLeaveTypeIds::CREATED))
            ->orderBy('id')
            ->get()->all();
    }

    /**
     * 数字の種別IDが残るイベント(id順)。
     *
     * @return list<object{id: int, aggregate_uuid: string, event_class: string, event_properties: string, created_at: string}>
     */
    public function legacyReferences(): array
    {
        $rows = DB::table('stored_events')
            ->whereIn('event_class', [...SpecialLeaveTypeReferences::EVENT_CLASSES, SpecialLeaveTypeReferences::DRAFTED_EVENT_CLASS])
            ->orderBy('id')
            ->get(['id', 'aggregate_uuid', 'event_class', 'event_properties', 'created_at'])
            ->all();

        return array_values(array_filter($rows, function (object $row): bool {
            $payload = json_decode((string) $row->event_properties, true) ?? [];
            foreach (SpecialLeaveTypeReferences::values((string) $row->event_class, $payload) as $value) {
                if (SpecialLeaveTypeIds::isLegacyNumber($value)) {
                    return true;
                }
            }

            return false;
        }));
    }

    public function count(): int
    {
        return count($this->legacyRows()) + count($this->legacyReferences());
    }

    public function isDestructive(): bool
    {
        return true;
    }

    /** @return list<string> */
    public function tables(): array
    {
        return ['special_leave_types'];
    }

    public function commandName(): string
    {
        return self::COMMAND;
    }

    public function rejectionMessage(int $count): string
    {
        return "旧形式の特別休暇の種別(イベントの無い種別の行・数字の種別IDが残るイベント)が{$count}件あります。作り直すと種別の表が消えて戻らないため拒否します。"
            .'先に運用コマンド『特別休暇の種別のイベント化』('.self::COMMAND.')を試し実行し、本実行してください。';
    }
}
