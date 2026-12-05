<?php

namespace App\Domain\Attendance\Reactors;

use App\Domain\Attendance\Commands\ApproveAttendanceMonth;
use App\Domain\EventSourcing\CommandBus;
use App\Domain\Workflow\Events\WorkflowRequestApproved;
use App\Models\AttendanceMonthWorkflowLink;
use Spatie\EventSourcing\EventHandlers\Reactors\Reactor;

/**
 * UC-A009: 月次勤怠申請のworkflow_requestが承認されたら、対象のattendance_month集約も承認する。
 * 承認通知はApproveWorkflowRequestHandler側で送られる。
 * ワークフローIDから月次勤怠を特定するのは対応表(attendance_month_workflow_links)だけで、
 * 対応が無い(月次勤怠の申請でない)場合は何もしない。
 */
class AttendanceMonthApprovalOnWorkflowRequestApprovedReactor extends Reactor
{
    public function __construct(private readonly CommandBus $commandBus) {}

    public function onWorkflowRequestApproved(WorkflowRequestApproved $event): void
    {
        $link = AttendanceMonthWorkflowLink::query()->find($event->aggregateRootUuid());

        if ($link === null) {
            return;
        }

        // approvedByUserIdがnullの場合、この承認はattendance_requires_approval=falseによる
        // 自動承認をApproveWorkflowRequestOnAttendanceMonthApprovedReactor経由で折り返した
        // だけであり、AttendanceMonthは既に承認済みのため下流への伝播は不要
        // (ApproveAttendanceMonthは承認者IDを必須とするコマンドでもある。
        // ExpenseClaimApprovalOnWorkflowRequestApprovedReactorと同じ理由)。
        if ($event->approvedByUserId === null) {
            return;
        }

        $this->commandBus->dispatch(new ApproveAttendanceMonth(
            $link->attendance_month_id,
            $event->approvedByUserId,
        ));
    }
}
