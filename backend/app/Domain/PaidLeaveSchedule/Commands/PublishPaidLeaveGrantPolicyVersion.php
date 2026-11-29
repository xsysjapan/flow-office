<?php

namespace App\Domain\PaidLeaveSchedule\Commands;

use App\Domain\EventSourcing\Contracts\Command;

/**
 * 法定の通常付与表の新しい版を公開する。版の番号は集約が採番する(既存の版は変更しない)。
 * `rows`は継続勤務月数・付与日数の全件。
 */
class PublishPaidLeaveGrantPolicyVersion implements Command
{
    /**
     * @param  list<array{continuous_service_months: int, grant_days: float}>  $rows
     */
    public function __construct(
        public readonly array $rows,
    ) {}
}
