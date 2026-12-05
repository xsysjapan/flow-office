<?php

namespace App\Domain\Attendance\Services;

use App\Domain\Attendance\Support\AttendanceDayLeaves;
use App\Domain\Attendance\Support\AttendanceShiftSwapRequests;
use App\Domain\EventSourcing\Exceptions\DomainRuleException;
use Illuminate\Support\Carbon;

/**
 * 月次勤怠の提出前に、対象月に申請中(承認待ち)の休暇・振替休日がないことを保証する(論点14。
 * 変更セット20261205-month-submit-guard-and-shiftswap-reactorで有給のみから全休暇・振替休日へ広げた)。
 *
 * 休暇(有給・特別休暇・代休)は勤怠の休暇ビュー(attendance_day_leaves)の申請中(submitted)の行、
 * 振替休日は勤怠の振替休日ビュー(attendance_shift_swap_requests)の申請中(pending。対象日・振替先日のどちらかが対象月)で判定する。
 * 差し戻された申請は申請前の状態のため対象外。承認済み・取消済みも対象外。
 *
 * あわせて、取消の申請中(承認済みの休暇の取消の申請。有給・特別休暇・代休のどれか)の休暇がある月も提出できない
 * (先に取消の申請の承認・差戻し・取下げを済ませる。段階③c)。
 */
class LeaveApprovalGuard
{
    public function __construct(
        private readonly AttendanceDayLeaves $leaves,
        private readonly AttendanceShiftSwapRequests $shiftSwaps,
    ) {}

    public function ensureApproved(string $userId, string $yearMonth): void
    {
        $periodStart = Carbon::parse($yearMonth.'-01');
        $periodEnd = $periodStart->copy()->endOfMonth();
        $from = $periodStart->toDateString();
        $to = $periodEnd->toDateString();

        if ($this->leaves->hasSubmittedIn($userId, $from, $to)) {
            throw new DomainRuleException('対象月に承認待ちの休暇申請があります。承認・差戻し・取下げを済ませてから月次勤怠を提出してください。');
        }

        if ($this->shiftSwaps->hasPendingIn($userId, $from, $to)) {
            throw new DomainRuleException('対象月に承認待ちの振替休日申請があります。承認・差戻し・取下げを済ませてから月次勤怠を提出してください。');
        }

        if ($this->leaves->hasCancellationRequestedIn($userId, $from, $to)) {
            throw new DomainRuleException('対象月に取消を申請中の休暇があります。取消の申請の承認・差戻しを済ませてから月次勤怠を提出してください。');
        }
    }
}
