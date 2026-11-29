<?php

namespace App\Domain\PaidLeaveSchedule\Aggregates;

use App\Domain\EventSourcing\Exceptions\DomainRuleException;
use App\Domain\PaidLeaveSchedule\Events\PaidLeaveGrantRuleCreated;
use App\Domain\PaidLeaveSchedule\Events\PaidLeaveGrantRuleDeleted;
use App\Domain\PaidLeaveSchedule\Events\PaidLeaveGrantRuleUpdated;
use App\Models\PaidLeaveGrantRule;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Spatie\EventSourcing\AggregateRoots\AggregateRoot;

/**
 * 有給の付与ルール1件の集約(主キーはUUID。docs/changesets/20261128-grant-rules-events 論点1)。
 *
 * 削除できるのは無効(is_active=false)のルールだけ(有効なルールは削除できない)。
 * 段(付与日数の表)は親のイベントが全件を持つ(段だけの変更はない)。
 */
class PaidLeaveGrantRuleAggregate extends AggregateRoot
{
    private bool $exists = false;

    /**
     * @var array{name: string, workStyleId: ?string, minAttendanceRate: int, firstGrantAfterMonths: int, grantCycleMonths: int, grantCycleType: string, isActive: bool, steps: list<array<string, mixed>>}|null
     */
    private ?array $state = null;

    /**
     * @param  list<array{grant_category: string, continuous_service_months: int, grant_days: int}>  $steps
     */
    public function create(
        string $name,
        ?string $workStyleId,
        int $minAttendanceRate,
        int $firstGrantAfterMonths,
        int $grantCycleMonths,
        string $grantCycleType,
        bool $isActive,
        array $steps,
    ): self {
        $this->recordThat(new PaidLeaveGrantRuleCreated(
            ruleId: $this->uuid(),
            name: $name,
            workStyleId: $workStyleId,
            minAttendanceRate: $minAttendanceRate,
            firstGrantAfterMonths: $firstGrantAfterMonths,
            grantCycleMonths: $grantCycleMonths,
            grantCycleType: $grantCycleType,
            isActive: $isActive,
            steps: $steps,
        ));

        return $this;
    }

    /**
     * @param  list<array{grant_category: string, continuous_service_months: int, grant_days: int}>  $steps
     */
    public function update(
        string $name,
        ?string $workStyleId,
        int $minAttendanceRate,
        int $firstGrantAfterMonths,
        int $grantCycleMonths,
        string $grantCycleType,
        bool $isActive,
        array $steps,
    ): self {
        $this->assertExists();

        $this->recordThat(new PaidLeaveGrantRuleUpdated(
            ruleId: $this->uuid(),
            name: $name,
            workStyleId: $workStyleId,
            minAttendanceRate: $minAttendanceRate,
            firstGrantAfterMonths: $firstGrantAfterMonths,
            grantCycleMonths: $grantCycleMonths,
            grantCycleType: $grantCycleType,
            isActive: $isActive,
            steps: $steps,
        ));

        return $this;
    }

    public function delete(): self
    {
        $this->assertExists();

        if ($this->state['isActive']) {
            throw new DomainRuleException('有効な付与ルールは削除できません。先に無効化してください。');
        }

        $this->recordThat(new PaidLeaveGrantRuleDeleted(ruleId: $this->uuid()));

        return $this;
    }

    /**
     * 現在の内容(存在しなければnull)。編集で送られなかった項目を補うために使う。
     *
     * @return array{name: string, workStyleId: ?string, minAttendanceRate: int, firstGrantAfterMonths: int, grantCycleMonths: int, grantCycleType: string, isActive: bool, steps: list<array<string, mixed>>}|null
     */
    public function currentState(): ?array
    {
        return $this->state;
    }

    private function assertExists(): void
    {
        if (! $this->exists) {
            throw (new ModelNotFoundException)->setModel(PaidLeaveGrantRule::class, [$this->uuid()]);
        }
    }

    protected function applyPaidLeaveGrantRuleCreated(PaidLeaveGrantRuleCreated $event): void
    {
        $this->applyState($event->name, $event->workStyleId, $event->minAttendanceRate, $event->firstGrantAfterMonths, $event->grantCycleMonths, $event->grantCycleType, $event->isActive, $event->steps);
    }

    protected function applyPaidLeaveGrantRuleUpdated(PaidLeaveGrantRuleUpdated $event): void
    {
        $this->applyState($event->name, $event->workStyleId, $event->minAttendanceRate, $event->firstGrantAfterMonths, $event->grantCycleMonths, $event->grantCycleType, $event->isActive, $event->steps);
    }

    protected function applyPaidLeaveGrantRuleDeleted(PaidLeaveGrantRuleDeleted $event): void
    {
        $this->exists = false;
        $this->state = null;
    }

    /**
     * @param  list<array<string, mixed>>  $steps
     */
    private function applyState(string $name, ?string $workStyleId, int $minAttendanceRate, int $firstGrantAfterMonths, int $grantCycleMonths, string $grantCycleType, bool $isActive, array $steps): void
    {
        $this->exists = true;
        $this->state = [
            'name' => $name,
            'workStyleId' => $workStyleId,
            'minAttendanceRate' => $minAttendanceRate,
            'firstGrantAfterMonths' => $firstGrantAfterMonths,
            'grantCycleMonths' => $grantCycleMonths,
            'grantCycleType' => $grantCycleType,
            'isActive' => $isActive,
            'steps' => $steps,
        ];
    }
}
