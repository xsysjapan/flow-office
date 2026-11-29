<?php

namespace App\Domain\PaidLeaveSchedule\Commands;

use App\Domain\EventSourcing\Contracts\Command;

/**
 * 法定の比例付与表の新しい版を公開する。版の番号は集約が採番する(既存の版は変更しない)。
 * `rows`は週所定労働日数区分・継続勤務月数・付与日数の全件。
 */
class PublishProportionalGrantPolicyVersion implements Command
{
    /**
     * @param  list<array{weekly_scheduled_days_category: string, continuous_service_months: int, grant_days: float}>  $rows
     */
    public function __construct(
        public readonly array $rows,
    ) {}
}
