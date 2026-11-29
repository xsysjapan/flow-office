<?php

namespace App\Domain\PaidLeaveSchedule\Handlers;

use App\Domain\EventSourcing\Contracts\Command;
use App\Domain\EventSourcing\Contracts\CommandHandler;
use App\Domain\PaidLeaveSchedule\Aggregates\PaidLeaveProportionalGrantPolicyAggregate;
use App\Domain\PaidLeaveSchedule\Commands\PublishProportionalGrantPolicyVersion;

/**
 * 法定の比例付与表の新しい版を公開する。効力の開始日は公開した日、有効で公開する。
 *
 * @implements CommandHandler<PublishProportionalGrantPolicyVersion>
 */
class PublishProportionalGrantPolicyVersionHandler implements CommandHandler
{
    /**
     * @return string 公開した版
     */
    public function handle(Command $command): mixed
    {
        assert($command instanceof PublishProportionalGrantPolicyVersion);

        $aggregate = PaidLeaveProportionalGrantPolicyAggregate::retrieve(PaidLeaveProportionalGrantPolicyAggregate::aggregateId());

        $version = $aggregate->publishVersion($command->rows, now()->toDateString(), true);

        $aggregate->persist();

        return $version;
    }
}
