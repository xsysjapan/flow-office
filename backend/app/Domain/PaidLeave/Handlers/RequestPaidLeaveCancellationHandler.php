<?php

namespace App\Domain\PaidLeave\Handlers;

use App\Domain\EventSourcing\Contracts\Command;
use App\Domain\EventSourcing\Contracts\CommandHandler;
use App\Domain\PaidLeaveRequest\Aggregates\PaidLeaveRequestAggregate;
use App\Domain\PaidLeave\Commands\RequestPaidLeaveCancellation;

/**
 * 承認済みの有給の取消の申請を開始する。有給申請の集約(承認済み・取消の申請中でない・申請者本人)へ
 * 記録するだけで、締められた日の拒否は勤怠側のReactor、取消の申請の提出はワークフロー側のReactorが行う(原則15)。
 * 承認の要否(承認不要の設定なら取消の申請を拒否)はワークフローの下書きのHandlerが判定する。
 *
 * viaReactor=true で同じワークフローの取消の申請が既に開始済みなら何もしない(冪等)。
 *
 * @implements CommandHandler<RequestPaidLeaveCancellation>
 */
class RequestPaidLeaveCancellationHandler implements CommandHandler
{
    public function handle(Command $command): mixed
    {
        assert($command instanceof RequestPaidLeaveCancellation);

        $aggregate = PaidLeaveRequestAggregate::retrieve($command->paidLeaveRequestId);

        if ($command->viaReactor && $aggregate->isCancellationPendingFor($command->workflowRequestId)) {
            return null;
        }

        $aggregate->requestCancellation(
            $command->requestedByUserId,
            $command->workflowRequestId,
            $command->approverUserId,
            $command->reason,
        )->persist();

        return null;
    }
}
