<?php

namespace App\Domain\Attendance\Reactors;

use App\Domain\Attendance\Commands\SubmitAttendanceMonth;
use App\Domain\EventSourcing\CommandBus;
use App\Domain\Workflow\Events\WorkflowRequestDrafted;
use App\Domain\Workflow\Support\WorkflowRequestNotificationContent;
use App\Models\AttendanceMonth;
use Spatie\EventSourcing\EventHandlers\Reactors\Reactor;

/**
 * UC-A008: 月次勤怠申請のworkflow_requestが下書き作成されたら、対象のattendance_month集約を
 * 実際に提出(= 提出・ロック・承認者への共有イベントの記録)する。
 *
 * 月次勤怠申請は「workflow_requestの下書き作成」を起点とするオーケストレーション型で、
 * ここから SubmitAttendanceMonth → attendance_month.shared →
 * SubmitWorkflowRequestOnAttendanceMonthSharedReactor → SubmitWorkflowRequest と
 * カスケードする(ルートCLAUDE.md「操作経路と業務ロジックを分離する」)。
 * 申請の内容(月次勤怠ID・申請者・承認者・タイトル)は`WorkflowRequestDrafted`のpayloadから取る
 * (workflow_requestsは読まない)。
 */
class AttendanceMonthLockOnWorkflowRequestDraftedReactor extends Reactor
{
    public function __construct(private readonly CommandBus $commandBus) {}

    public function onWorkflowRequestDrafted(WorkflowRequestDrafted $event): void
    {
        if ($event->subjectType !== WorkflowRequestNotificationContent::ATTENDANCE_MONTH
            || $event->subjectId === null
            || $event->approverUserId === null) {
            return;
        }

        // 初回提出ではattendance_monthsの行がまだ存在しない(集約IDだけがsubject_idとして
        // 先に確定している)ため、その場合は申請のpayloadのタイトルから年月を復元する。
        $month = AttendanceMonth::query()->find($event->subjectId);

        $yearMonth = $month?->year_month ?? $this->yearMonthFromTitle($event->title);

        if ($yearMonth === null) {
            return;
        }

        $this->commandBus->dispatch(new SubmitAttendanceMonth(
            userId: $month?->user_id ?? $event->applicantUserId,
            yearMonth: $yearMonth,
            approverUserId: $event->approverUserId,
            attendanceMonthId: $event->subjectId,
            workflowRequestId: $event->aggregateRootUuid(),
        ));
    }

    /** タイトルは AttendanceController が "{yearMonth} 月次勤怠" 形式で組み立てている。 */
    private function yearMonthFromTitle(string $title): ?string
    {
        return preg_match('/\d{4}-\d{2}/', $title, $matches) === 1 ? $matches[0] : null;
    }
}
