<?php

namespace App\Domain\Attendance\Reactors;

use App\Domain\Attendance\Commands\ReturnAttendanceMonth;
use App\Domain\EventSourcing\CommandBus;
use App\Domain\Workflow\Events\WorkflowRequestReturned;
use App\Models\AttendanceMonthWorkflowLink;
use Spatie\EventSourcing\EventHandlers\Reactors\Reactor;

/**
 * UC-A010: 月次勤怠申請のworkflow_requestが差戻されたら、対象のattendance_month集約も
 * 差戻す(提出時のロックもここで解除される)。差戻し通知は
 * ReturnWorkflowRequestHandler側で送られる。
 * ワークフローIDから月次勤怠を特定するのは対応表(attendance_month_workflow_links)だけ。
 */
class AttendanceMonthReturnOnWorkflowRequestReturnedReactor extends Reactor
{
    public function __construct(private readonly CommandBus $commandBus) {}

    public function onWorkflowRequestReturned(WorkflowRequestReturned $event): void
    {
        $link = AttendanceMonthWorkflowLink::query()->find($event->aggregateRootUuid());

        if ($link === null) {
            return;
        }

        $this->commandBus->dispatch(new ReturnAttendanceMonth(
            $link->attendance_month_id,
            $event->returnedByUserId,
            $event->comment,
        ));
    }
}
