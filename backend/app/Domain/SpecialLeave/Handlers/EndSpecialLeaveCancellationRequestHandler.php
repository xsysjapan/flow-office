<?php

namespace App\Domain\SpecialLeave\Handlers;

use App\Domain\EventSourcing\Contracts\Command;
use App\Domain\EventSourcing\Contracts\CommandHandler;
use App\Domain\Leave\Support\LeaveCancellationRequestStatus;
use App\Domain\SpecialLeave\Aggregates\SpecialLeaveRequestAggregate;
use App\Domain\SpecialLeave\Commands\EndSpecialLeaveCancellationRequest;

/**
 * 承認済みの特別休暇の取消の申請を終わらせる。承認(approved)は取消の申請の終わりに続けて特別休暇の取消を記録し、
 * 差戻し・取下げ(returned・cancelled)は取消の申請の終わりだけを記録する(特別休暇申請は承認済みのまま)。
 *
 * viaReactor=true でその取消の申請が申請中でなければ何もしない(冪等。特別休暇の取消で自動の取下げが
 * 連鎖したときなど)。
 *
 * @implements CommandHandler<EndSpecialLeaveCancellationRequest>
 */
class EndSpecialLeaveCancellationRequestHandler implements CommandHandler
{
    public function handle(Command $command): mixed
    {
        assert($command instanceof EndSpecialLeaveCancellationRequest);

        $aggregate = SpecialLeaveRequestAggregate::retrieve($command->specialLeaveRequestId);

        if ($command->viaReactor && ! $aggregate->isCancellationPendingFor($command->workflowRequestId)) {
            return null;
        }

        if ($command->outcome === LeaveCancellationRequestStatus::APPROVED) {
            $aggregate->approveCancellation($command->workflowRequestId, $command->endedByUserId)->persist();

            return null;
        }

        $aggregate->endCancellationRequest($command->workflowRequestId, $command->outcome, $command->endedByUserId, $command->isRejection)->persist();

        return null;
    }
}
