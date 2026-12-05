<?php

namespace App\Domain\Attendance\Projectors;

use App\Domain\ShiftSwap\Events\ShiftSwapRequestApproved;
use App\Domain\ShiftSwap\Events\ShiftSwapRequestCancelled;
use App\Domain\ShiftSwap\Events\ShiftSwapRequested;
use App\Domain\ShiftSwap\Events\ShiftSwapRequestReturned;
use App\Models\AttendanceShiftSwapRequest;
use Illuminate\Support\Carbon;
use Spatie\EventSourcing\EventHandlers\Projectors\Projector;

/**
 * 振替休日申請文脈のイベント(shift_swap.*)から attendance_shift_swap_requests(勤怠の振替休日ビュー)を作る
 * (.claude/skills/add-projection 参照)。行のキーは申請ID(request_id)。
 *
 * 入力は振替休日申請のイベントだけで、ShiftSwapの表(shift_swap_requests)は読まない。承認・差戻し・取消でも
 * 行は削除せず status を変える。Requested は updateOrCreate、それ以外は update で書くため再処理しても結果は同じ。
 */
class AttendanceShiftSwapRequestProjector extends Projector
{
    public function onShiftSwapRequested(ShiftSwapRequested $event): void
    {
        AttendanceShiftSwapRequest::query()->updateOrCreate(
            ['request_id' => $event->aggregateRootUuid()],
            [
                'employee_id' => $event->userId,
                'target_date' => Carbon::parse($event->targetDate)->toDateString(),
                'substitute_date' => Carbon::parse($event->substituteDate)->toDateString(),
                'status' => AttendanceShiftSwapRequest::STATUS_PENDING,
            ],
        );
    }

    public function onShiftSwapRequestApproved(ShiftSwapRequestApproved $event): void
    {
        $this->transition($event->aggregateRootUuid(), AttendanceShiftSwapRequest::STATUS_APPROVED);
    }

    public function onShiftSwapRequestReturned(ShiftSwapRequestReturned $event): void
    {
        $this->transition($event->aggregateRootUuid(), AttendanceShiftSwapRequest::STATUS_RETURNED);
    }

    public function onShiftSwapRequestCancelled(ShiftSwapRequestCancelled $event): void
    {
        $this->transition($event->aggregateRootUuid(), AttendanceShiftSwapRequest::STATUS_CANCELLED);
    }

    /** 行が無ければ何もしない(再生の順序に依存させない)。 */
    private function transition(string $requestId, string $status): void
    {
        AttendanceShiftSwapRequest::query()->where('request_id', $requestId)->update(['status' => $status]);
    }
}
