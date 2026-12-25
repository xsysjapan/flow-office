<?php

namespace App\Domain\PaidLeaveRequest\Aggregates;

use App\Domain\EventSourcing\Exceptions\DomainRuleException;
use App\Domain\Leave\Support\LeaveCancellationRequestStatus;
use App\Domain\Leave\Support\LeaveRequestDates;
use App\Domain\PaidLeaveRequest\Events\PaidLeaveRequestLifecycleApproved;
use App\Domain\PaidLeaveRequest\Events\PaidLeaveRequestLifecycleCancelled;
use App\Domain\PaidLeaveRequest\Events\PaidLeaveRequestLifecycleRequested;
use App\Domain\PaidLeaveRequest\Events\PaidLeaveRequestLifecycleResubmitted;
use App\Domain\PaidLeaveRequest\Events\PaidLeaveRequestLifecycleReturned;
use App\Domain\PaidLeaveRequest\Events\PaidLeaveRequestLifecycleShared;
use App\Domain\PaidLeaveRequest\Events\PaidLeaveRequestLifecycleCancellationEnded;
use App\Domain\PaidLeaveRequest\Events\PaidLeaveRequestLifecycleCancellationRequested;
use Spatie\EventSourcing\AggregateRoots\AggregateRoot;

/**
 * 有給申請の集約(集約ID=申請ID)。申請の状態(申請中・差戻し・承認済み・取消)と、申請の内容
 * (申請者・対象日・取得単位・承認者など。遷移イベントに載せて残数・勤怠の連鎖へ渡す)を持つ。
 * 残数・消化記録(usage)は有給口座(PaidLeaveAccount)の集約が持ち、本集約は関与しない。
 *
 * 状態遷移: none → submitted(申請中) → approved / returned / cancelled、
 * approved → cancelled。returnedは終わり(取消・再提出なし。再申請は新しい申請)。旧イベントのResubmittedはapplyだけ残す。
 * 承認済みの休暇は取消の申請(requestCancellation)を出せる(取消の申請中は2つ目を出せない)。承認(approveCancellation)で取消、
 * 差戻し・取下げ(endCancellationRequest)で承認済みのまま(取消の申請が終わる)。
 *
 * 冪等性(viaReactorの既に目的の状態なら何もしない)は呼び出し側(Handler)が
 * isXxx()で判断する。本集約は不正な遷移を DomainRuleException で拒否する。
 * Eloquent・DB・Facadeには依存しない。
 */
class PaidLeaveRequestAggregate extends AggregateRoot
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

    /** 申請者。 */
    private ?string $userId = null;

    /** 承認者(承認不要時の申請は申請者自身)。 */
    private ?string $approverUserId = null;

    private ?string $targetDate = null;

    private ?string $leaveType = null;

    private ?float $hours = null;

    private ?float $requestedDays = null;

    private ?string $reason = null;

    private ?string $requestGroupId = null;

    private ?string $workflowRequestId = null;

    public function request(
        string $userId,
        array $dates,
        string $leaveType,
        ?float $hours,
        float $requestedDays,
        ?string $approverUserId,
        ?string $reason,
        ?string $requestGroupId = null,
        ?string $workflowRequestId = null,
    ): self {
        if ($this->status !== self::STATUS_NONE) {
            throw new DomainRuleException('既に申請されている有給申請です。');
        }

        $dates = LeaveRequestDates::normalize($dates, $leaveType);

        $this->recordThat(new PaidLeaveRequestLifecycleRequested(
            userId: $userId,
            targetDate: $dates[0],
            dates: $dates,
            leaveType: $leaveType,
            hours: $hours,
            requestedDays: $requestedDays,
            approverUserId: $approverUserId,
            reason: $reason,
            requestGroupId: $requestGroupId,
            workflowRequestId: $workflowRequestId,
        ));

        return $this;
    }

    public function share(string $workflowRequestId): self
    {
        $this->assertStatus([self::STATUS_SUBMITTED], '申請中でない有給申請は提出できません。');

        $this->recordThat(new PaidLeaveRequestLifecycleShared(workflowRequestId: $workflowRequestId));

        return $this;
    }

    public function approve(?string $approvedByUserId): self
    {
        $this->assertStatus([self::STATUS_SUBMITTED], '申請中でない有給申請は承認できません。');

        $this->recordThat(new PaidLeaveRequestLifecycleApproved(
            approvedByUserId: $approvedByUserId,
            userId: $this->userId,
        ));

        return $this;
    }

    public function return(?string $returnedByUserId, ?string $comment, bool $isRejection = false): self
    {
        $this->assertStatus([self::STATUS_SUBMITTED], '申請中でない有給申請は差し戻せません。');

        $this->recordThat(new PaidLeaveRequestLifecycleReturned(
            returnedByUserId: $returnedByUserId,
            comment: $comment,
            userId: $this->userId,
            isRejection: $isRejection,
        ));

        return $this;
    }

    public function cancel(?string $cancelledByUserId, ?string $reason): self
    {
        $this->assertStatus(
            [self::STATUS_SUBMITTED, self::STATUS_APPROVED],
            '取消できない状態の有給申請です。',
        );

        $this->recordThat(new PaidLeaveRequestLifecycleCancelled(
            cancelledByUserId: $cancelledByUserId,
            reason: $reason,
            userId: $this->userId,
        ));

        return $this;
    }

    /**
     * 承認済みの有給の取消の申請を開始する。承認済みで、取消の申請中でなく、申請者本人であること。
     * 締められた日を含むかの判定は勤怠文脈のReactor(PaidLeaveRequestLifecycleCancellationRequestedを受ける)が行い、例外で拒否する。
     */
    public function requestCancellation(string $requestedByUserId, string $workflowRequestId, ?string $approverUserId, ?string $reason): self
    {
        $this->assertStatus([self::STATUS_APPROVED], '取消の申請ができるのは承認済みの有給申請だけです。');

        if ($this->userId !== $requestedByUserId) {
            throw new DomainRuleException('自分の有給申請のみ取消を申請できます。');
        }

        if ($this->cancellationPending) {
            throw new DomainRuleException('この有給申請は既に取消を申請中です。');
        }

        $this->recordThat(new PaidLeaveRequestLifecycleCancellationRequested(
            userId: $this->userId,
            workflowRequestId: $workflowRequestId,
            approverUserId: $approverUserId,
            reason: $reason,
        ));

        return $this;
    }

    /**
     * 取消の申請の承認: 取消の申請の終わり(approved)を記録し、続けて有給を取り消す(取消の理由は専用の文言)。
     * 残数の戻し・勤怠の解除は取消のイベントを受けた各文脈のReactorが行う。
     */
    public function approveCancellation(string $workflowRequestId, ?string $approvedByUserId): self
    {
        $this->assertCancellationPending($workflowRequestId);
        $this->assertStatus([self::STATUS_APPROVED], '承認済みでない有給申請は取消の申請の承認で取り消せません。');

        $this->recordThat(new PaidLeaveRequestLifecycleCancellationEnded(
            userId: $this->userId,
            workflowRequestId: $workflowRequestId,
            outcome: LeaveCancellationRequestStatus::APPROVED,
            endedByUserId: $approvedByUserId,
        ));

        return $this->cancel((string) ($approvedByUserId ?? $this->userId), LeaveCancellationRequestStatus::APPROVAL_CANCEL_REASON);
    }

    /**
     * 取消の申請の終わり(差戻し・取下げ)を記録する。有給申請の状態は変えない。
     * outcomeはreturned・cancelled(承認はapproveCancellation)。
     */
    public function endCancellationRequest(string $workflowRequestId, string $outcome, ?string $endedByUserId, bool $isRejection = false): self
    {
        if (! in_array($outcome, [LeaveCancellationRequestStatus::RETURNED, LeaveCancellationRequestStatus::CANCELLED], true)) {
            throw new DomainRuleException('取消の申請の終わりの種類が不正です。');
        }

        $this->assertCancellationPending($workflowRequestId);

        $this->recordThat(new PaidLeaveRequestLifecycleCancellationEnded(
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

    /** 申請者(申請前はnull)。 */
    public function userId(): ?string
    {
        return $this->userId;
    }

    /** 承認者(申請前・承認不要時の申請者プレースホルダを含む。申請前はnull)。 */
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

    protected function applyPaidLeaveRequestLifecycleRequested(PaidLeaveRequestLifecycleRequested $event): void
    {
        $this->status = self::STATUS_SUBMITTED;
        $this->applyDetails(
            $event->userId,
            $event->approverUserId,
            $event->days()[0],
            $event->leaveType,
            $event->hours,
            $event->requestedDays,
            $event->reason,
            $event->requestGroupId,
            $event->workflowRequestId,
        );
    }

    protected function applyPaidLeaveRequestLifecycleShared(PaidLeaveRequestLifecycleShared $event): void
    {
        $this->workflowRequestId = $event->workflowRequestId;
    }

    protected function applyPaidLeaveRequestLifecycleApproved(PaidLeaveRequestLifecycleApproved $event): void
    {
        $this->status = self::STATUS_APPROVED;
    }

    protected function applyPaidLeaveRequestLifecycleReturned(PaidLeaveRequestLifecycleReturned $event): void
    {
        $this->status = self::STATUS_RETURNED;
    }

    protected function applyPaidLeaveRequestLifecycleResubmitted(PaidLeaveRequestLifecycleResubmitted $event): void
    {
        $this->status = self::STATUS_SUBMITTED;
    }

    protected function applyPaidLeaveRequestLifecycleCancelled(PaidLeaveRequestLifecycleCancelled $event): void
    {
        $this->status = self::STATUS_CANCELLED;
    }

    protected function applyPaidLeaveRequestLifecycleCancellationRequested(PaidLeaveRequestLifecycleCancellationRequested $event): void
    {
        $this->cancellationPending = true;
        $this->cancellationWorkflowRequestId = $event->workflowRequestId;
    }

    protected function applyPaidLeaveRequestLifecycleCancellationEnded(PaidLeaveRequestLifecycleCancellationEnded $event): void
    {
        $this->cancellationPending = false;
        $this->cancellationWorkflowRequestId = null;
    }

    private function applyDetails(
        string $userId,
        ?string $approverUserId,
        string $targetDate,
        string $leaveType,
        ?float $hours,
        float $requestedDays,
        ?string $reason,
        ?string $requestGroupId,
        ?string $workflowRequestId,
    ): void {
        $this->userId = $userId;
        $this->approverUserId = $approverUserId;
        $this->targetDate = $targetDate;
        $this->leaveType = $leaveType;
        $this->hours = $hours;
        $this->requestedDays = $requestedDays;
        $this->reason = $reason;
        $this->requestGroupId = $requestGroupId;
        $this->workflowRequestId = $workflowRequestId;
    }
}
