<?php

namespace App\Domain\EventSourcing\Rebuild;

/**
 * 旧形式のデータ(イベントに対応しない行・旧い整数のID等)が残っているかを調べる検出器の共通の口。
 *
 * - `isDestructive()`: 作り直すと、その表の旧形式の行が消えて戻らないか(イベントから作れないもの)。
 *   true の検出器は、移行(`commandName()`)以外の作り直しを拒否する。移行の作り直しでは、移行が処理しない検出器の表を
 *   作り直しの対象から外して保持する(`ReadModelRebuilder::rebuild()`)。
 * - `tables()`: 保持の対象になりうる表(破壊的な検出器だけが使う)。
 * - `rejectionMessage()`: 作り直しを拒否するときの文言(移行の運用コマンドを案内する)。
 */
interface LegacyDataDetector
{
    public function count(): int;

    public function isDestructive(): bool;

    /** @return list<string> */
    public function tables(): array;

    public function commandName(): string;

    public function rejectionMessage(int $count): string;
}
