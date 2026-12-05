<?php

namespace App\Domain\SpecialLeave\Events;

use Spatie\EventSourcing\StoredEvents\ShouldBeStored;

/**
 * special_leave_type.created
 *
 * 特別休暇の種別が作成されたことを表す。全項目を持つ(差分にしない)。
 * 集約ID(aggregate_root_uuid)が種別のID。作り直し(再生)で同じ行を作るため、既定値を決めた後の値を書く。
 */
class SpecialLeaveTypeCreated extends ShouldBeStored
{
    public function __construct(
        public readonly string $name,
        public readonly bool $isActive,
        public readonly bool $requiresGrant,
    ) {}
}
