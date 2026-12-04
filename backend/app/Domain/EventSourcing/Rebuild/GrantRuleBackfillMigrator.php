<?php

namespace App\Domain\EventSourcing\Rebuild;

/**
 * 旧形式の付与ルール・付与表の行に、作成・版の公開のイベントを作る段の口(リリース移行の段(4))。
 *
 * 試し実行・本実行・バックアップ・作り直し・検証の手順は、統括役(`ReleaseMigrator`・`events:migrate-release`)が1つのトランザクションで行う。
 * 単独の移行コマンドは削除済み(docs/changesets/20261204-test-speed-and-migration-cleanup 論点B)。
 * 移行のイベントは作らず、作成・版の公開のイベントを過去の時刻で記録する(番号の振り直しは基底クラス `StoredEventBackfillMigrator::renumber`)。
 */
final class GrantRuleBackfillMigrator extends StoredEventBackfillMigrator
{
    public const BACKUP_PREFIX = 'stored_events_backup_grantrules_';

    public function __construct(
        private readonly GrantRuleBackfillPlanner $planner,
        ReadModelRebuilder $rebuilder,
    ) {
        parent::__construct($rebuilder);
    }

    /** リリース移行の段(4): 計画(読み取りのみ)。種別の対応表は特別休暇の計画から渡す(期待値の読み替えに使う)。 */
    public function plan(array $typeMap): array
    {
        return $this->planner->plan($typeMap);
    }

    /**
     * リリース移行の段(4): 作り直した後、付与ルール・付与表の内容が移行の前の内容(読み替えたもの)と一致する表の一覧(一致しない表の名前)。
     * 空なら合格。作り直した後に呼ぶ。
     *
     * @param  array{expected: array<string, list<string>>}  $plan
     * @return list<string>
     */
    public function mismatchedTables(array $plan): array
    {
        $after = GrantRuleSignatures::capture();

        return array_values(array_filter(
            GrantRuleSignatures::TABLES,
            fn (string $table) => $after[$table] !== $plan['expected'][$table],
        ));
    }
}
