<?php

namespace App\Domain\Attendance\Reactors;

use App\Domain\Attendance\Commands\RevertApprovedAttendanceMonthByRequest;
use App\Domain\EventSourcing\CommandBus;
use App\Domain\Workflow\Events\WorkflowRequestApproved;
use App\Models\AttendanceConfirmationRevertWorkflowLink;
use Spatie\EventSourcing\EventHandlers\Reactors\Reactor;

/**
 * 勤怠確定取消依頼(attendance_confirmation_revert)が承認されたら、申請者本人の月次勤怠の
 * 確定を即時に取り消す。同期Reactorのため、取り消せない場合(承認待ち・締め済み・月なし)の
 * DomainRuleExceptionで承認ごとロールバックされる。
 *
 * 申請者・対象年月・理由は対応表(attendance_confirmation_revert_workflow_links)から取り、
 * workflow_requestsは読まない。対象の月の特定と状態の判定は勤怠側のHandlerが行う。
 * 対応が無い(確定取消依頼でない)場合は何もしない。
 */
class AttendanceMonthRevertOnConfirmationRevertRequestApprovedReactor extends Reactor
{
    public function __construct(private readonly CommandBus $commandBus) {}

    public function onWorkflowRequestApproved(WorkflowRequestApproved $event): void
    {
        $link = AttendanceConfirmationRevertWorkflowLink::query()->find($event->aggregateRootUuid());

        if ($link === null) {
            return;
        }

        $this->commandBus->dispatch(new RevertApprovedAttendanceMonthByRequest(
            userId: $link->applicant_user_id,
            yearMonth: $link->target_year_month,
            reason: $link->reason,
            workflowRequestId: $event->aggregateRootUuid(),
            revertedByUserId: $event->approvedByUserId,
        ));
    }
}
