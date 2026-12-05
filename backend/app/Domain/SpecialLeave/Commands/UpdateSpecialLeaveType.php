<?php

namespace App\Domain\SpecialLeave\Commands;

use App\Domain\EventSourcing\Contracts\Command;

/**
 * 特別休暇の種別を更新する。省略した項目(null)は既存の値を維持する(集約の現在値を使う)。
 */
class UpdateSpecialLeaveType implements Command
{
    public function __construct(
        public readonly string $specialLeaveTypeId,
        public readonly string $name,
        public readonly ?bool $isActive,
        public readonly ?bool $requiresGrant,
    ) {}
}
