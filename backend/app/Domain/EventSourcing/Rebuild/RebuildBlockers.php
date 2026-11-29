<?php

namespace App\Domain\EventSourcing\Rebuild;

/**
 * 作り直しを止めうる旧形式データの検出器の一覧(検出器のクラス名 => 検出器)。
 *
 * 通常の作り直し(`read-models:rebuild`)は、どれか1つでも件数が0でなければ拒否する。移行の作り直しは、自分の検出器を
 * 処理対象として渡し、他の破壊的な検出器の表を保持する(`ReadModelRebuilder::rebuild()`)。
 */
final class RebuildBlockers
{
    /** 旧形式のデータを一括で補正するリリース移行の運用コマンド(`events:migrate-release`)。拒否の文言はこれを案内する。 */
    public const RELEASE_COMMAND = 'events:migrate-release';

    /** @return array<class-string<LegacyDataDetector>, LegacyDataDetector> */
    public static function detectors(): array
    {
        return [
            LegacyBooleanPropertyDetector::class => new LegacyBooleanPropertyDetector,
            LegacyUserSettingsDetector::class => new LegacyUserSettingsDetector,
            LegacyCalendarBulkOperationTargetIdDetector::class => new LegacyCalendarBulkOperationTargetIdDetector,
            LegacyGrantRuleDetector::class => new LegacyGrantRuleDetector,
            LegacySpecialLeaveTypeDetector::class => new LegacySpecialLeaveTypeDetector,
            LegacyWorkflowDraftedDetector::class => new LegacyWorkflowDraftedDetector,
        ];
    }

    /** 拒否の文言の末尾(リリース移行の案内)。各検出器の`rejectionMessage()`が使う。 */
    public static function releaseGuidance(): string
    {
        return '先に運用コマンド『リリース移行』('.self::RELEASE_COMMAND.')を試し実行し、本実行してください。';
    }

    /**
     * 件数が0でない検出器(クラス名 => [検出器, 件数])。
     *
     * @return array<class-string<LegacyDataDetector>, array{0: LegacyDataDetector, 1: int}>
     */
    public static function pending(): array
    {
        $pending = [];
        foreach (self::detectors() as $class => $detector) {
            $count = $detector->count();
            if ($count > 0) {
                $pending[$class] = [$detector, $count];
            }
        }

        return $pending;
    }

    /**
     * 移行が`$handled`を処理するときに保持する表(処理しない保留中の破壊的な検出器の表)。
     * 通常の作り直し(`$handled`が空)で保留中が1つでもあれば、拒否の例外を投げる。
     * 移行が処理しない保留中で破壊的でない検出器があれば、同じく拒否する。
     *
     * @param  list<class-string<LegacyDataDetector>>  $handled
     * @return list<string>
     */
    public static function preservedTables(array $handled): array
    {
        $preserved = [];
        foreach (self::pending() as $class => [$detector, $count]) {
            if (in_array($class, $handled, true)) {
                continue;
            }
            if ($handled === [] || ! $detector->isDestructive()) {
                throw new \RuntimeException($detector->rejectionMessage($count));
            }
            $preserved = [...$preserved, ...$detector->tables()];
        }

        return array_values(array_unique($preserved));
    }
}
