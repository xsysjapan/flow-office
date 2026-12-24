<?php

namespace App\Domain\SpecialLeave\Aggregates;

use App\Domain\EventSourcing\Exceptions\DomainRuleException;
use App\Domain\Leave\Support\LeaveCancellationRequestStatus;
use App\Domain\Leave\Support\LeaveRequestDates;
use App\Domain\SpecialLeave\Events\SpecialLeaveRequestApproved;
use App\Domain\SpecialLeave\Events\SpecialLeaveRequestCancelled;
use App\Domain\SpecialLeave\Events\SpecialLeaveRequested;
use App\Domain\SpecialLeave\Events\SpecialLeaveRequestResubmitted;
use App\Domain\SpecialLeave\Events\SpecialLeaveRequestReturned;
use App\Domain\SpecialLeave\Events\SpecialLeaveRequestShared;
use App\Domain\SpecialLeave\Events\SpecialLeaveRequestCancellationEnded;
use App\Domain\SpecialLeave\Events\SpecialLeaveRequestCancellationRequested;
use Spatie\EventSourcing\AggregateRoots\AggregateRoot;

/**
 * 特別休暇申請の集約(集約ID=申請ID)。申請の状態(申請中・差戻し・承認済み・取消)と、申請の内容
 * (申請者・対象日・取得単位・承認者など。遷移イベントに載せて残数・勤怠の連鎖へ渡す)だけを持つ。
 * 残数・消化記録は特別休暇口座(SpecialLeaveAccount)、勤怠の休暇は勤怠の休暇ビューが持ち、本集約は関与しない。
 *
 * 状態遷移: none → submitted(申請中) → approved / returned / cancelled、
 * approved → cancelled。returnedは終わり(取消・再提出なし。再申請は新しい申請)。旧イベントのResubmittedはapplyだけ残す。
 * 承認済みの休暇は取消の申請(requestCancellation)を出せる(取消の申請中は2つ目を出せない)。承認(approveCancellation)で取消、
 * 差戻し・取下げ(endCancellationRequest)で承認済みのまま(取消の申請が終わる)。
 *
 * 冪等性(viaReactorで既に目的の状態なら何もしない)は呼び出し側(Handler)がisXxx()で判断する。
 * 本集約は不正な遷移を DomainRuleException で拒否する。Eloquent・DB・Facadeには依存しない。
 */
class SpecialLeaveRequestAggregate extends AggregateRoot
{
    private const STATUS_NONE = 'none';

    private const STATUS_SUBMITTED = 'submitted';

    private const STATUS_RETURNED = 'returned';

    private const STATUS_APPROVED = 'approved';

    private const STATUS_CANCELLED = 'cancelled';

    private string $status = self::STATUS_NONE;

    /** 取消の申請中か(承認済みの休暇の取消の申請。開始から承認・差戻し・取下げまで)。 */
    private bool $cancellationPending = false;

    /** 取消の申請中のワークフローID(取消の申請中でなければnull)。 */
    private ?string $cancellationWorkflowRequestId = null;

    private ?string $userId = null;

    private ?string $specialLeaveTypeId = null;

    private ?string $targetDate = null;

    private ?string $leaveType = null;

    private ?float $hours = null;

    private ?float $requestedDays = null;

    /** 承認者(承認不要時の申請は申請者自身。申請前はnull)。 */
    private ?string $approverUserId = null;

    private ?string $reason = null;

    private ?string $requestGroupId = null;

    private ?string $workflowRequestId = null;

    public function request(
        string $userId,
        string $specialLeaveTypeId,
        array $dates,
        string $leaveType,
        ?float $hours,
        float $requestedDays,
        string $approverUserId,
        ?string $reason,
        ?string $requestGroupId = null,
    ): self {
        if ($this->status !== self::STATUS_NONE) {
            throw new DomainRuleException('既に申請されている特別休暇申請です。');
        }

        $dates = LeaveRequestDates::normalize($dates, $leaveType);

        $this->recordThat(new SpecialLeaveRequested(
            userId: $userId,
            specialLeaveTypeId: $specialLeaveTypeId,
            targetDate: $dates[0],
            dates: $dates,
            leaveType: $leaveType,
            hours: $hours,
            requestedDays: $requestedDays,
            approverUserId: $approverUserId,
            reason: $reason,
            requestGroupId: $requestGroupId,
        ));

        return $this;
    }

    /** 申請したワークフローを提出済みとして対応付ける(ワークフローの提出はWorkflow側のReactorが行う)。 */
    public function share(string $workflowRequestId): self
    {
        $this->assertStatus([self::STATUS_SUBMITTED], '申請中でない特別休暇申請は提出できません。');

        $this->recordThat(new SpecialLeaveRequestShared(workflowRequestId: $workflowRequestId));

        return $this;
    }

    /**
     * 承認する。requiresGrantは種別の「残数を要するか」(承認時の充当に使う。口座側のReactorへ渡す)。
     */
    public function approve(?string $approvedByUserId, bool $requiresGrant): self
    {
        $this->assertStatus([self::STATUS_SUBMITTED], '申請中でない特別休暇申請は承認できません。');

        $this->recordThat(new SpecialLeaveRequestApproved(
            approvedByUserId: $approvedByUserId,
            userId: $this->userId,
            specialLeaveTypeId: $this->specialLeaveTypeId,
            targetDate: $this->targetDate,
            leaveType: $this->leaveType,
            hours: $this->hours,
            requestedDays: $this->requestedDays,
            requiresGrant: $requiresGrant,
        ));

        return $this;
    }

    public function returnRequest(string $returnedByUserId, string $comment, bool $isRejection = false): self
    {
        $this->assertStatus([self::STATUS_SUBMITTED], '申請中でない特別休暇申請は差し戻せません。');

        $this->recordThat(new SpecialLeaveRequestReturned(
            returnedByUserId: $returnedByUserId,
            comment: $comment,
            userId: $this->userId,
            specialLeaveTypeId: $this->specialLeaveTypeId,
            targetDate: $this->targetDate,
            leaveType: $this->leaveType,
            hours: $this->hours,
            requestedDays: $this->requestedDays,
            isRejection: $isRejection,
        ));

        return $this;
    }

    public function cancel(string $cancelledByUserId, ?string $reason = null): self
    {
        $this->assertStatus(
            [self::STATUS_SUBMITTED, self::STATUS_APPROVED],
            '取消できない状態の特別休暇申請です。',
        );

        $this->recordThat(new SpecialLeaveRequestCancelled(
            cancelledByUserId: $cancelledByUserId,
            userId: $this->userId,
            specialLeaveTypeId: $this->specialLeaveTypeId,
            targetDate: $this->targetDate,
            leaveType: $this->leaveType,
            hours: $this->hours,
            requestedDays: $this->requestedDays,
            reason: $reason,
        ));

        return $this;
    }

    /**
     * 承認済みの特別休暇の取消の申請を開始する。承認済みで、取消の申請中でなく、申請者本人であること。
     * 締められた日を含むかの判定は勤怠文脈のReactor(SpecialLeaveRequestCancellationRequestedを受ける)が行い、例外で拒否する。
     */
    public function requestCancellation(string $requestedByUserId, string $workflowRequestId, ?string $approverUserId, ?string $reason): self
    {
        $this->assertStatus([self::STATUS_APPROVED], '取消の申請ができるのは承認済みの特別休暇申請だけです。');

        if ($this->userId !== $requestedByUserId) {
            throw new DomainRuleException('自分の特別休暇申請のみ取消を申請できます。');
        }

        if ($this->cancellationPending) {
            throw new DomainRuleException('この特別休暇申請は既に取消を申請中です。');
        }

        $this->recordThat(new SpecialLeaveRequestCancellationRequested(
            userId: $this->userId,
            workflowRequestId: $workflowRequestId,
            approverUserId: $approverUserId,
            reason: $reason,
        ));

        return $this;
    }

    /**
     * 取消の申請の承認: 取消の申請の終わり(approved)を記録し、続けて特別休暇を取り消す(取消の理由は専用の文言)。
     * 残数の戻し・勤怠の解除は取消のイベントを受けた各文脈のReactorが行う。
     */
    public function approveCancellation(string $workflowRequestId, ?string $approvedByUserId): self
    {
        $this->assertCancellationPending($workflowRequestId);
        $this->assertStatus([self::STATUS_APPROVED], '承認済みでない特別休暇申請は取消の申請の承認で取り消せません。');

        $this->recordThat(new SpecialLeaveRequestCancellationEnded(
            userId: $this->userId,
            workflowRequestId: $workflowRequestId,
            outcome: LeaveCancellationRequestStatus::APPROVED,
            endedByUserId: $approvedByUserId,
        ));

        return $this->cancel((string) ($approvedByUserId ?? $this->userId), LeaveCancellationRequestStatus::APPROVAL_CANCEL_REASON);
    }

    /**
     * 取消の申請の終わり(差戻し・取下げ)を記録する。特別休暇申請の状態は変えない。
     * outcomeはreturned・cancelled(承認はapproveCancellation)。
     */
    public function endCancellationRequest(string $workflowRequestId, string $outcome, ?string $endedByUserId, bool $isRejection = false): self
    {
        if (! in_array($outcome, [LeaveCancellationRequestStatus::RETURNED, LeaveCancellationRequestStatus::CANCELLED], true)) {
            throw new DomainRuleException('取消の申請の終わりの種類が不正です。');
        }

        $this->assertCancellationPending($workflowRequestId);

        $this->recordThat(new SpecialLeaveRequestCancellationEnded(
            userId: $this->userId,
            workflowRequestId: $workflowRequestId,
            outcome: $outcome,
            endedByUserId: $endedByUserId,
            isRejection: $isRejection,
        ));

        return $this;
    }

    /** 取消の申請中か。 */
    public function isCancellationPending(): bool
    {
        return $this->cancellationPending;
    }

    /** 指定のワークフローが、今の取消の申請中のものか(Reactorからの冪等な終わりの判定に使う)。 */
    public function isCancellationPendingFor(string $workflowRequestId): bool
    {
        return $this->cancellationPending && $this->cancellationWorkflowRequestId === $workflowRequestId;
    }

    private function assertCancellationPending(string $workflowRequestId): void
    {
        if (! $this->isCancellationPendingFor($workflowRequestId)) {
            throw new DomainRuleException('この取消の申請は申請中ではありません。');
        }
    }

    /** 現在の状態。申請前は'none'。 */
    public function status(): string
    {
        return $this->status;
    }

    public function userId(): ?string
    {
        return $this->userId;
    }

    public function specialLeaveTypeId(): ?string
    {
        return $this->specialLeaveTypeId;
    }

    public function approverUserId(): ?string
    {
        return $this->approverUserId;
    }

    public function isSubmitted(): bool
    {
        return $this->status === self::STATUS_SUBMITTED;
    }

    public function isReturned(): bool
    {
        return $this->status === self::STATUS_RETURNED;
    }

    public function isApproved(): bool
    {
        return $this->status === self::STATUS_APPROVED;
    }

    public function isCancelled(): bool
    {
        return $this->status === self::STATUS_CANCELLED;
    }

    /** @param string[] $allowed */
    private function assertStatus(array $allowed, string $message): void
    {
        if (! in_array($this->status, $allowed, true)) {
            throw new DomainRuleException($message);
        }
    }

    protected function applySpecialLeaveRequested(SpecialLeaveRequested $event): void
    {
        $this->status = self::STATUS_SUBMITTED;
        $this->applyDetails(
            $event->userId,
            $event->specialLeaveTypeId,
            $event->days()[0],
            $event->leaveType,
            $event->hours,
            $event->requestedDays,
            $event->approverUserId,
            $event->reason,
            $event->requestGroupId,
        );
    }

    protected function applySpecialLeaveRequestShared(SpecialLeaveRequestShared $event): void
    {
        $this->workflowRequestId = $event->workflowRequestId;
    }

    protected function applySpecialLeaveRequestApproved(SpecialLeaveRequestApproved $event): void
    {
        $this->status = self::STATUS_APPROVED;
    }

    protected function applySpecialLeaveRequestReturned(SpecialLeaveRequestReturned $event): void
    {
        $this->status = self::STATUS_RETURNED;
    }

    protected function applySpecialLeaveRequestResubmitted(SpecialLeaveRequestResubmitted $event): void
    {
        $this->status = self::STATUS_SUBMITTED;
    }

    protected function applySpecialLeaveRequestCancelled(SpecialLeaveRequestCancelled $event): void
    {
        $this->status = self::STATUS_CANCELLED;
    }

    protected function applySpecialLeaveRequestCancellationRequested(SpecialLeaveRequestCancellationRequested $event): void
    {
        $this->cancellationPending = true;
        $this->cancellationWorkflowRequestId = $event->workflowRequestId;
    }

    protected function applySpecialLeaveRequestCancellationEnded(SpecialLeaveRequestCancellationEnded $event): void
    {
        $this->cancellationPending = false;
        $this->cancellationWorkflowRequestId = null;
    }

    private function applyDetails(
        string $userId,
        string $specialLeaveTypeId,
        string $targetDate,
        string $leaveType,
        ?float $hours,
        float $requestedDays,
        ?string $approverUserId,
        ?string $reason,
        ?string $requestGroupId,
    ): void {
        $this->userId = $userId;
        $this->specialLeaveTypeId = $specialLeaveTypeId;
        $this->targetDate = $targetDate;
        $this->leaveType = $leaveType;
        $this->hours = $hours;
        $this->requestedDays = $requestedDays;
        $this->approverUserId = $approverUserId;
        $this->reason = $reason;
        $this->requestGroupId = $requestGroupId;
    }
}
