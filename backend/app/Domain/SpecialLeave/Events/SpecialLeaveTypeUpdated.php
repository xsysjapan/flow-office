<?php

namespace App\Domain\SpecialLeave\Events;

use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

/**
 * special_leave_type.updated
 *
 * 特別休暇の種別が更新されたことを表す。全項目を持つ(差分にしない。省略された項目は更新前の値を入れてある)。
 */
class SpecialLeaveTypeUpdated extends ShouldBeStored
{
    public function __construct(
        public readonly string $name,
        public readonly bool $isActive,
        public readonly bool $requiresGrant,
    ) {}
}
