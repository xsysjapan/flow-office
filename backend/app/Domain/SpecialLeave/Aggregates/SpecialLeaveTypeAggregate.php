<?php

namespace App\Domain\SpecialLeave\Aggregates;

use App\Domain\EventSourcing\Exceptions\DomainRuleException;
use App\Domain\SpecialLeave\Events\SpecialLeaveTypeCreated;
use App\Domain\SpecialLeave\Events\SpecialLeaveTypeUpdated;
use Spatie\EventSourcing\AggregateRoots\AggregateRoot;

/**
 * 特別休暇の種別1件の集約(集約IDは種別のUUID)。
 * 状態(名前・有効・事前付与の要否)は持ち、更新で省略された項目は現在値を使う。
 */
class SpecialLeaveTypeAggregate extends AggregateRoot
{
    private bool $exists = false;

    private string $name = '';

    private bool $isActive = true;

    private bool $requiresGrant = true;

    public function recordCreated(string $name, bool $isActive, bool $requiresGrant): self
    {
        $this->assertValidName($name);

        $this->recordThat(new SpecialLeaveTypeCreated(
            name: $name,
            isActive: $isActive,
            requiresGrant: $requiresGrant,
        ));

        return $this;
    }

    public function recordUpdated(string $name, ?bool $isActive, ?bool $requiresGrant): self
    {
        if (! $this->exists) {
            throw new DomainRuleException('特別休暇の種別が見つかりません。');
        }
        $this->assertValidName($name);

        $this->recordThat(new SpecialLeaveTypeUpdated(
            name: $name,
            isActive: $isActive ?? $this->isActive,
            requiresGrant: $requiresGrant ?? $this->requiresGrant,
        ));

        return $this;
    }

    protected function applySpecialLeaveTypeCreated(SpecialLeaveTypeCreated $event): void
    {
        $this->exists = true;
        $this->name = $event->name;
        $this->isActive = $event->isActive;
        $this->requiresGrant = $event->requiresGrant;
    }

    protected function applySpecialLeaveTypeUpdated(SpecialLeaveTypeUpdated $event): void
    {
        $this->name = $event->name;
        $this->isActive = $event->isActive;
        $this->requiresGrant = $event->requiresGrant;
    }

    private function assertValidName(string $name): void
    {
        if (trim($name) === '') {
            throw new DomainRuleException('特別休暇の種別名を入力してください。');
        }
    }
}
