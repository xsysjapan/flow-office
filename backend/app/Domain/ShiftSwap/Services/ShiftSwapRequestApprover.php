<?php

namespace App\Domain\ShiftSwap\Services;

use App\Domain\EventSourcing\Exceptions\DomainRuleException;
use App\Domain\ShiftSwap\Aggregates\ShiftSwapRequestAggregate;
use App\Models\ShiftSwapRequest;
use App\Models\ShiftSwapRequestStatus;

/**
 * 振替休日申請の承認の記録。承認のCommand(ApproveShiftSwapRequestHandler)と、承認不要の設定での直接の申請
 * (RequestShiftSwapHandlerが申請の記録の後に続けて承認を記録する)で共通に使う。
 *
 * ここでは ShiftSwapRequestApproved の記録だけを行う。勤務予定(employee_calendar_entries)の入れ替えは
 * 勤怠文脈のReactor(EmployeeScheduleOnShiftSwapRequestApprovedReactor)が同じトランザクションの連鎖で行う
 * (原則15。振替先日の勤務予定の作成・締め判定・実績判定も勤怠側)。
 */
class ShiftSwapRequestApprover
{
    public function approve(string $shiftSwapRequestId, ?string $approvedByUserId): ShiftSwapRequest
    {
        $request = ShiftSwapRequest::query()->findOrFail($shiftSwapRequestId);

        if ($request->status !== ShiftSwapRequestStatus::SUBMITTED) {
            throw new DomainRuleException('提出済みの振替休日申請のみ承認できます。');
        }

        // approvedByUserIdがnullの場合は「承認ワークフロー不要」設定による承認不要の即時確定
        // (RequestShiftSwapHandlerの承認不要の設定での直接の申請)であり、承認者チェックそのものを行わない。
        if ($approvedByUserId !== null && $request->approver_user_id !== $approvedByUserId) {
            throw new DomainRuleException('指定された承認者のみ承認できます。');
        }

        ShiftSwapRequestAggregate::retrieve($request->id)->approve($approvedByUserId)->persist();

        return ShiftSwapRequest::query()->findOrFail($request->id);
    }
}
