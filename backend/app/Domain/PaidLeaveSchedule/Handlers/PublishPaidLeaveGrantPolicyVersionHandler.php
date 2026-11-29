<?php

namespace App\Domain\PaidLeaveSchedule\Handlers;

use App\Domain\EventSourcing\Contracts\Command;
use App\Domain\EventSourcing\Contracts\CommandHandler;
use App\Domain\PaidLeaveSchedule\Aggregates\PaidLeaveGrantPolicyAggregate;
use App\Domain\PaidLeaveSchedule\Commands\PublishPaidLeaveGrantPolicyVersion;

/**
 * 法定の通常付与表の新しい版を公開する。効力の開始日は公開した日、有効で公開する。
 *
 * @implements CommandHandler<PublishPaidLeaveGrantPolicyVersion>
 */
class PublishPaidLeaveGrantPolicyVersionHandler implements CommandHandler
{
    /**
     * @return string 公開した版
     */
    public function handle(Command $command): mixed
    {
        assert($command instanceof PublishPaidLeaveGrantPolicyVersion);

        $aggregate = PaidLeaveGrantPolicyAggregate::retrieve(PaidLeaveGrantPolicyAggregate::aggregateId());

        $version = $aggregate->publishVersion($command->rows, now()->toDateString(), true);

        $aggregate->persist();

        return $version;
    }
}
