<?php

namespace App\Domain\EventSourcing\Rebuild;

use RuntimeException;

/**
 * 特別休暇の種別を、イベントから作る状態へ移す段の口(変更セット 20261129-special-leave-type-events 論点3)。
 *
 * 試し実行・本実行・バックアップ・作り直し・検証の手順は、統括役(`ReleaseMigrator`・`events:migrate-release`)が1つのトランザクションで行う。
 * 単独の移行コマンドは削除済み(docs/changesets/20261204-test-speed-and-migration-cleanup 論点B)。
 * 旧い行の種別ごとに created を作り、種別IDを持つイベントの数字の参照を uuid5 へ読み替える(`remapPayload`)。
 *
 * 付与ルールの移行とは、どちらが先でも同じ最終状態になる(付与ルールの移行は、種別が移行済みならuuid5、そうでなければ数字のまま書く)。
 */
final class SpecialLeaveTypeBackfillMigrator extends StoredEventBackfillMigrator
{
    public const BACKUP_PREFIX = 'stored_events_backup_sltypes_';

    /** @var array<string, string> 旧ID => uuid5(移行の計画。payload の読み替えに使う) */
    private array $map = [];

    public function __construct(
        private readonly SpecialLeaveTypeBackfillPlanner $planner,
        ReadModelRebuilder $rebuilder,
    ) {
        parent::__construct($rebuilder);
    }

    /**
     * 種別IDを持つイベントの数字の参照を、uuid5 へ読み替える(対応表に無い数字は止める)。
     */
    protected function remapPayload(string $eventClass, string $json, array $targets): ?string
    {
        $changed = null;
        $payload = json_decode($json, true);
        if (is_array($payload) && SpecialLeaveTypeReferences::concerns($eventClass)) {
            $rewritten = SpecialLeaveTypeReferences::rewrite($eventClass, $payload, fn (mixed $value): mixed => $this->mapValue($value));
            if ($rewritten !== null) {
                $changed = json_encode($rewritten, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                $json = $changed;
            }
        }

        return parent::remapPayload($eventClass, $json, $targets) ?? $changed;
    }

    private function mapValue(mixed $value): mixed
    {
        if (! SpecialLeaveTypeIds::isLegacyNumber($value)) {
            return $value;
        }
        $key = (string) $value;
        if (! isset($this->map[$key])) {
            throw new RuntimeException("対応表に無い種別ID({$key})を読み替えられません。");
        }

        return $this->map[$key];
    }

    /**
     * リリース移行の段(4): 計画(読み取りのみ)。種別の対応表を、この移行の payload の読み替えに使うために保持する。
     *
     * @return array{events: list<array<string, mixed>>, map: array<string, string>, mapping: list<array<string, mixed>>, counts: array<string, mixed>, expected: array<string, list<string>>}
     */
    public function plan(array $preserved = []): array
    {
        $plan = $this->planner->plan($preserved);
        $this->map = $plan['map'];

        return $plan;
    }

    /**
     * リリース移行の段(4): 作り直した後、種別の表・申請の表などが移行の前の内容(読み替えたもの)と一致しない表の名前。空なら合格。
     *
     * @param  array{expected: array<string, list<string>>}  $plan
     * @return list<string>
     */
    public function mismatchedTables(array $plan): array
    {
        $after = SpecialLeaveTypeSignatures::capture([], []);

        // 特別休暇の付与ルールの表は、付与ルールの移行(`GrantRuleSignatures`。種別の対応表で読み替えた期待値)で検証する。
        // ここで同じ表を別の期待値で比べると、ルールの番号の読み替えの分だけ食い違うため、この段では比べない。
        $tables = array_values(array_diff(SpecialLeaveTypeSignatures::TABLES, [GrantRuleSignatures::SPECIAL_RULE_TABLE]));

        return array_values(array_filter(
            $tables,
            fn (string $table) => $after[$table] !== $plan['expected'][$table],
        ));
    }
}
