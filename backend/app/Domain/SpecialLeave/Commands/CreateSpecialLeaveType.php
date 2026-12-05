<?php

namespace App\Domain\SpecialLeave\Commands;

use App\Domain\EventSourcing\Contracts\Command;

/**
 * 特別休暇の種別を1件作成する(1種別=1集約。更新は UpdateSpecialLeaveType)。
 *
 * 省略可能な項目(null)の既定値(有効・事前付与が必要)は CreateSpecialLeaveTypeHandler で決めてイベントに全項目を書く。
 */
class CreateSpecialLeaveType implements Command
{
    public function __construct(
        public readonly string $name,
        public readonly ?bool $isActive,
        public readonly ?bool $requiresGrant,
    ) {}
}
