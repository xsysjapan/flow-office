<?php

namespace App\Domain\Attendance\Reactors;

use App\Domain\Attendance\Commands\ApplyLeaveToAttendanceDay;
use App\Domain\Attendance\Commands\RecalculateAttendanceDayForLeave;
use App\Domain\Attendance\Commands\ReleaseLeaveFromAttendanceDay;
use App\Domain\Attendance\Support\AttendanceDayLeaves;
use App\Domain\EventSourcing\CommandBus;
use App\Domain\PaidLeaveRequest\Events\PaidLeaveRequestLifecycleApproved;
use App\Domain\PaidLeaveRequest\Events\PaidLeaveRequestLifecycleCancelled;
use App\Domain\PaidLeaveRequest\Events\PaidLeaveRequestLifecycleRequested;
use App\Domain\PaidLeaveRequest\Events\PaidLeaveRequestLifecycleResubmitted;
use App\Domain\PaidLeaveRequest\Events\PaidLeaveRequestLifecycleReturned;
use App\Models\AttendanceDayLeave;
use Spatie\EventSourcing\EventHandlers\Reactors\Reactor;

/**
 * 休暇申請文脈の変化(有給申請 paid_leave_request.*)を受けて、勤怠日へ休暇を反映する(勤怠文脈のReactor。原則15)。
 *
 * - requested / resubmitted → ApplyLeaveToAttendanceDay(締め判定・同日衝突判定・勤怠日の作成・日次計算)
 * - approved → RecalculateAttendanceDayForLeave(締め判定・日次計算)
 * - returned / cancelled → ReleaseLeaveFromAttendanceDay(締め判定・勤怠日の削除または日次計算)
 *
 * 休暇ビュー(attendance_day_leaves)のProjectorは同じイベントのReactorより先に処理される前提で、
 * 対象日・取得単位は休暇ビューの行から読む。特別休暇・代休はこのReactorの対象外(配線替えのときに追加する)。
 * 期間・複数日の申請は日ごとにCommandを出す(requested は`days()`の日、approved・returned・cancelled は日を持たないため、自文脈の休暇ビューの申請の行の日)。
 * 全て viaReactor=true で発行し、initiatedByUserId は連鎖の起点の操作者を引き継ぐ。
 * 例外は連鎖全体(申請・承認の状態変更を含む)を取り消す。
 */
class AttendanceDayOnPaidLeaveRequestReactor extends Reactor
{
    public function __construct(
        private readonly CommandBus $commandBus,
        private readonly AttendanceDayLeaves $leaves,
    ) {}

    public function onPaidLeaveRequestLifecycleRequested(PaidLeaveRequestLifecycleRequested $event): void
    {
        foreach ($event->days() as $workDate) {
            $this->commandBus->dispatch(new ApplyLeaveToAttendanceDay(
                userId: $event->userId,
                workDate: $workDate,
                leaveKind: AttendanceDayLeave::KIND_PAID,
                leaveRequestId: $event->aggregateRootUuid(),
                viaReactor: true,
                initiatedByUserId: $event->userId,
            ));
        }
    }

    public function onPaidLeaveRequestLifecycleResubmitted(PaidLeaveRequestLifecycleResubmitted $event): void
    {
        foreach ([$event->targetDate] as $workDate) {
            $this->commandBus->dispatch(new ApplyLeaveToAttendanceDay(
                userId: $event->userId,
                workDate: $workDate,
                leaveKind: AttendanceDayLeave::KIND_PAID,
                leaveRequestId: $event->aggregateRootUuid(),
                viaReactor: true,
                initiatedByUserId: $event->resubmittedByUserId ?? $event->userId,
            ));
        }
    }

    public function onPaidLeaveRequestLifecycleApproved(PaidLeaveRequestLifecycleApproved $event): void
    {
        foreach ($this->leaves->datesOfRequest(AttendanceDayLeave::KIND_PAID, $event->aggregateRootUuid()) as $workDate) {
            $this->commandBus->dispatch(new RecalculateAttendanceDayForLeave(
                leaveKind: AttendanceDayLeave::KIND_PAID,
                leaveRequestId: $event->aggregateRootUuid(),
                workDate: $workDate,
                viaReactor: true,
                initiatedByUserId: $event->approvedByUserId,
            ));
        }
    }

    public function onPaidLeaveRequestLifecycleReturned(PaidLeaveRequestLifecycleReturned $event): void
    {
        foreach ($this->leaves->datesOfRequest(AttendanceDayLeave::KIND_PAID, $event->aggregateRootUuid()) as $workDate) {
            $this->commandBus->dispatch(new ReleaseLeaveFromAttendanceDay(
                leaveKind: AttendanceDayLeave::KIND_PAID,
                leaveRequestId: $event->aggregateRootUuid(),
                workDate: $workDate,
                viaReactor: true,
                initiatedByUserId: $event->returnedByUserId,
            ));
        }
    }

    public function onPaidLeaveRequestLifecycleCancelled(PaidLeaveRequestLifecycleCancelled $event): void
    {
        foreach ($this->leaves->datesOfRequest(AttendanceDayLeave::KIND_PAID, $event->aggregateRootUuid()) as $workDate) {
            $this->commandBus->dispatch(new ReleaseLeaveFromAttendanceDay(
                leaveKind: AttendanceDayLeave::KIND_PAID,
                leaveRequestId: $event->aggregateRootUuid(),
                workDate: $workDate,
                viaReactor: true,
                initiatedByUserId: $event->cancelledByUserId,
            ));
        }
    }
}
