<?php

namespace App\Domain\PaidLeaveSchedule\Aggregates;

use App\Domain\PaidLeaveSchedule\Events\PaidLeaveGrantPolicyVersionPublished;
use App\Domain\PaidLeaveSchedule\Support\GrantPolicyVersion;
use Illuminate\Validation\ValidationException;
use Ramsey\Uuid\Uuid;
use Spatie\EventSourcing\AggregateRoots\AggregateRoot;

/**
 * 法定の通常付与表(`paid_leave_grant_policies`)の集約。表ごとに1つ(IDは固定のUUID5)。
 * 公開済みの版を状態に持ち、版の採番(最大+1)をここで守る。既存の版は変更・削除しない。
 */
class PaidLeaveGrantPolicyAggregate extends AggregateRoot
{
    /** @var list<string> */
    private array $versions = [];

    public static function aggregateId(): string
    {
        return Uuid::uuid5(Uuid::NAMESPACE_URL, 'paid-leave-grant-policy')->toString();
    }

    /**
     * 新しい版を公開する。版の番号を返す。
     *
     * @param  list<array{continuous_service_months: int, grant_days: float}>  $rows
     */
    public function publishVersion(array $rows, ?string $effectiveFrom, bool $isActive): string
    {
        $months = array_map(fn (array $row) => $row['continuous_service_months'], $rows);
        if (count($months) !== count(array_unique($months))) {
            throw ValidationException::withMessages([
                'rows' => ['continuous_service_monthsは重複できません。'],
            ]);
        }

        $version = GrantPolicyVersion::next($this->versions);

        $this->recordThat(new PaidLeaveGrantPolicyVersionPublished(
            version: $version,
            effectiveFrom: $effectiveFrom,
            isActive: $isActive,
            rows: $rows,
        ));

        return $version;
    }

    protected function applyPaidLeaveGrantPolicyVersionPublished(PaidLeaveGrantPolicyVersionPublished $event): void
    {
        $this->versions[] = $event->version;
    }
}
