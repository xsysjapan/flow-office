<?php

namespace App\Domain\Attendance\Reactors;

use App\Domain\Attendance\Commands\ReturnAttendanceMonth;
use App\Domain\EventSourcing\CommandBus;
use App\Domain\Workflow\Events\WorkflowRequestRejected;
use App\Domain\Workflow\Events\WorkflowRequestReturned;
use App\Models\AttendanceMonthWorkflowLink;
use Spatie\EventSourcing\EventHandlers\Reactors\Reactor;

/**
 * UC-A010: 月次勤怠申請のworkflow_requestが差戻されたら、対象のattendance_month集約も
 * 差戻す(提出時のロックもここで解除される)。差戻し通知は
 * ReturnWorkflowRequestHandler側で送られる。
 * 却下(WorkflowRequestRejected)も同じ結果にする(業務側は差戻しと同じ。changeset 20261224-rejection-final-state)。
 * ワークフローIDから月次勤怠を特定するのは対応表(attendance_month_workflow_links)だけ。
 */
class AttendanceMonthReturnOnWorkflowRequestReturnedReactor extends Reactor
{
    public function __construct(private readonly CommandBus $commandBus) {}

    public function onWorkflowRequestReturned(WorkflowRequestReturned $event): void
    {
        $this->returnMonth($event->aggregateRootUuid(), $event->returnedByUserId, $event->comment);
    }

    public function onWorkflowRequestRejected(WorkflowRequestRejected $event): void
    {
        $this->returnMonth($event->aggregateRootUuid(), $event->rejectedByUserId, $event->reason, isRejection: true);
    }

    private function returnMonth(string $workflowRequestId, string $byUserId, string $comment, bool $isRejection = false): void
    {
        $link = AttendanceMonthWorkflowLink::query()->find($workflowRequestId);

        if ($link === null) {
            return;
        }

        $this->commandBus->dispatch(new ReturnAttendanceMonth(
            $link->attendance_month_id,
            $byUserId,
            $comment,
            isRejection: $isRejection,
        ));
    }
}
