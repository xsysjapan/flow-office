<?php

namespace App\Domain\EventSourcing\Rebuild;

/**
 * 対象行のidが旧い体系のままの取消イベント(calendar_bulk_operation.reverted)の件数
 * (docs/changesets/20261123-rebuild-drift-fixes/spec.md 論点3)。読み取りのみ。
 * 件数が0でない間は、作り直すと旧idの行が消えて対応表を作れなくなるため、ReadModelの作り直しを拒否する。
 */
final class LegacyCalendarBulkOperationTargetIdDetector implements LegacyDataDetector
{
    public const COMMAND = 'events:fix-calendar-bulk-operation-target-ids';

    public function count(): int
    {
        return (new CalendarBulkOperationTargetIdPlanner)->uncorrectedCount();
    }

    public function isDestructive(): bool
    {
        return false;
    }

    /** @return list<string> */
    public function tables(): array
    {
        return [];
    }

    public function commandName(): string
    {
        return self::COMMAND;
    }

    public function rejectionMessage(int $count): string
    {
        return "対象行のidが旧い体系の一括操作の取消イベントが{$count}件あります。作り直すと旧idの行が消えて対応表を作れないため拒否します。".RebuildBlockers::releaseGuidance();
    }
}
