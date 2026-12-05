<?php

namespace App\Domain\Attendance\Reactors;

use App\Domain\Attendance\Commands\SwapEmployeeSchedule;
use App\Domain\Attendance\Support\AttendanceShiftSwapRequests;
use App\Domain\EventSourcing\CommandBus;
use App\Domain\ShiftSwap\Events\ShiftSwapRequestApproved;
use Spatie\EventSourcing\EventHandlers\Reactors\Reactor;

/**
 * 振替休日申請の承認(ShiftSwapRequestApproved。振替休日申請文脈のイベント)を受けて、勤務予定の対象日と振替先日を
 * 入れ替える(勤怠文脈のReactor。原則15)。通常の承認(ワークフロー経由)と承認不要の直接の申請の両方で、
 * 同じイベントが記録されるため、このReactorが1か所で受ける。
 *
 * 承認のイベントは社員・日付を持たないため、自文脈の振替休日ビュー(attendance_shift_swap_requests)から引く
 * (ShiftSwapの表は読まない)。SwapEmployeeScheduleをviaReactor=trueで発行し、initiatedByUserId は承認者
 * (承認不要の直接の申請ではnull)。例外(締め済み・実績あり・働き方を特定できない等)は連鎖全体(承認の記録を含む)を取り消す。
 */
class EmployeeScheduleOnShiftSwapRequestApprovedReactor extends Reactor
{
    public function __construct(
        private readonly CommandBus $commandBus,
        private readonly AttendanceShiftSwapRequests $shiftSwaps,
    ) {}

    public function onShiftSwapRequestApproved(ShiftSwapRequestApproved $event): void
    {
        $requestId = $event->aggregateRootUuid();
        $request = $this->shiftSwaps->findByRequest($requestId);

        if ($request === null) {
            throw new \LogicException("振替休日ビューに申請がありません: {$requestId}");
        }

        $this->commandBus->dispatch(new SwapEmployeeSchedule(
            shiftSwapRequestId: $requestId,
            userId: $request['employee_id'],
            targetDate: $request['target_date'],
            substituteDate: $request['substitute_date'],
            viaReactor: true,
            initiatedByUserId: $event->approvedByUserId,
        ));
    }
}
