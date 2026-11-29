<?php

namespace App\Domain\SpecialLeave\Commands;

use App\Domain\EventSourcing\Contracts\Command;

/**
 * 特別休暇の付与ルールを1件作成する(1ルール=1集約。更新・削除のCommandは無い)。
 *
 * 省略可能な項目(null)の既定値(最低出勤率80・初回付与0か月・付与周期12か月・失効なし・有効)は
 * CreateSpecialLeaveGrantRuleHandler で決めてイベントに全項目を書く(DBの列の既定値に頼らない)。
 * `$actorUserId`はシーダー・オンボーディングなどシステムが作る場合はnull。
 *
 * @param  list<array{continuous_service_months: int, grant_days: int}>  $steps  段(勤続月数と付与日数)の全件
 */
class CreateSpecialLeaveGrantRule implements Command
{
    public function __construct(
        public readonly string $specialLeaveTypeId,
        public readonly string $name,
        public readonly ?string $workStyleId,
        public readonly ?int $minAttendanceRate,
        public readonly ?int $firstGrantAfterMonths,
        public readonly ?int $grantCycleMonths,
        public readonly ?int $expiresAfterMonths,
        public readonly ?bool $isActive,
        public readonly array $steps,
        public readonly ?string $actorUserId,
    ) {}
}
