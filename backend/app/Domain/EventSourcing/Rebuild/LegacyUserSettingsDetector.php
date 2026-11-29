<?php

namespace App\Domain\EventSourcing\Rebuild;

/**
 * 利用者の作成系イベントのうち、タイムゾーン・テナントIDのキーが無い(未補正の)ものの件数
 * (docs/changesets/20261124-user-projection-settings-at-replay/spec.md 論点2)。読み取りのみ。
 * 件数が0でない間は、作り直すと Projector が「未補正のイベント」で例外になる(または値が変わる)ため、ReadModelの作り直しを拒否する。
 */
final class LegacyUserSettingsDetector implements LegacyDataDetector
{
    public const COMMAND = 'events:fix-user-settings-at-replay';

    public function count(): int
    {
        return (new UserSettingsAtReplayPlanner)->uncorrectedCount();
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
        return "タイムゾーン・テナントIDが記録されていない(未補正の)利用者のイベントが{$count}件あります。作り直すとProjectorが例外になるため拒否します。".RebuildBlockers::releaseGuidance();
    }
}
