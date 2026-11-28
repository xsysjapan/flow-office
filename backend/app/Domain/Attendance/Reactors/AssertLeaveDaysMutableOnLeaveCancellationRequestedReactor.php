<?php

namespace App\Domain\Attendance\Reactors;

use App\Domain\Attendance\Services\AttendanceEditGuard;
use App\Domain\Attendance\Support\AttendanceDayLeaves;
use App\Domain\CompensatoryLeave\Events\CompensatoryLeaveRequestCancellationRequested;
use App\Domain\EventSourcing\Exceptions\DomainRuleException;
use App\Domain\PaidLeaveRequest\Events\PaidLeaveRequestLifecycleCancellationRequested;
use App\Domain\SpecialLeave\Events\SpecialLeaveRequestCancellationRequested;
use App\Models\AttendanceDayLeave;
use Spatie\EventSourcing\EventHandlers\Reactors\Reactor;

/**
 * 承認済みの休暇の取消の申請の開始(`*.cancellation_requested`。有給・特別休暇・代休)を受けて、その休暇の
 * どれか1日でも締められた日(月次勤怠の提出済み以降・ロック中)なら取消の申請を拒否する(勤怠文脈のReactor。原則15)。
 * 休暇の解除は管理者の例外なしで締めの判定を通る(AttendanceEditGuard)ため、承認しても取り消せない休暇の
 * 取消の申請を、出す時点で止める。休暇の日は自文脈の休暇ビュー(attendance_day_leaves)から読む。
 * 例外は連鎖全体(取消の申請のワークフローの下書きを含む)を取り消す。何も書かない(判定だけ)。
 */
class AssertLeaveDaysMutableOnLeaveCancellationRequestedReactor extends Reactor
{
    public function __construct(
        private readonly AttendanceEditGuard $guard,
        private readonly AttendanceDayLeaves $leaves,
    ) {}

    public function onPaidLeaveRequestLifecycleCancellationRequested(PaidLeaveRequestLifecycleCancellationRequested $event): void
    {
        $this->assertMutable(AttendanceDayLeave::KIND_PAID, $event->aggregateRootUuid(), $event->userId);
    }

    public function onSpecialLeaveRequestCancellationRequested(SpecialLeaveRequestCancellationRequested $event): void
    {
        $this->assertMutable(AttendanceDayLeave::KIND_SPECIAL, $event->aggregateRootUuid(), $event->userId);
    }

    public function onCompensatoryLeaveRequestCancellationRequested(CompensatoryLeaveRequestCancellationRequested $event): void
    {
        $this->assertMutable(AttendanceDayLeave::KIND_COMPENSATORY, $event->aggregateRootUuid(), $event->userId);
    }

    private function assertMutable(string $leaveKind, string $leaveRequestId, string $userId): void
    {
        foreach ($this->leaves->datesOfRequest($leaveKind, $leaveRequestId) as $workDate) {
            if (! $this->guard->isMutable(null, $userId, $workDate)) {
                throw new DomainRuleException("{$workDate}は提出済み以降の月次勤怠に含まれるため、この休暇の取消は申請できません。");
            }
        }
    }
}
