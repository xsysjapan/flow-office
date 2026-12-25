<?php

namespace App\Domain\CompensatoryLeave\Aggregates;

use App\Domain\CompensatoryLeave\Events\CompensatoryLeaveRequestApproved;
use App\Domain\CompensatoryLeave\Events\CompensatoryLeaveRequestCancelled;
use App\Domain\CompensatoryLeave\Events\CompensatoryLeaveRequested;
use App\Domain\CompensatoryLeave\Events\CompensatoryLeaveRequestResubmitted;
use App\Domain\CompensatoryLeave\Events\CompensatoryLeaveRequestReturned;
use App\Domain\CompensatoryLeave\Events\CompensatoryLeaveRequestShared;
use App\Domain\CompensatoryLeave\Events\CompensatoryLeaveRequestCancellationEnded;
use App\Domain\CompensatoryLeave\Events\CompensatoryLeaveRequestCancellationRequested;
use App\Domain\EventSourcing\Exceptions\DomainRuleException;
use App\Domain\Leave\Support\LeaveCancellationRequestStatus;
use App\Domain\Leave\Support\LeaveRequestDates;
use Spatie\EventSourcing\AggregateRoots\AggregateRoot;

/**
 * 代休申請の集約(集約ID=申請ID)。申請の状態(申請中・差戻し・承認済み・取消)と、申請の内容
 * (申請者・対象日・取得単位・申請日数・承認者など。遷移イベントに載せて残数・勤怠の連鎖へ渡す)だけを持つ。
 * 残数・消化記録は代休口座(CompensatoryLeaveAccount)、勤怠の休暇は勤怠の休暇ビューが持ち、本集約は関与しない。
 *
 * 状態遷移: none → submitted(申請中) → approved / returned / cancelled、
 * approved → cancelled。returnedは終わり(取消・再提出なし。再申請は新しい申請)。旧イベントのResubmittedはapplyだけ残す。
 * 承認済みの休暇は取消の申請(requestCancellation)を出せる(取消の申請中は2つ目を出せない)。承認(approveCancellation)で取消、
 * 差戻し・取下げ(endCancellationRequest)で承認済みのまま(取消の申請が終わる)。
 *
 * 冪等性(viaReactorで既に目的の状態なら何もしない)は呼び出し側(Handler)がisXxx()で判断する。
 * 本集約は不正な遷移を DomainRuleException で拒否する。Eloquent・DB・Facadeには依存しない。
 * (SpecialLeaveRequestAggregateと同じ形。)
 */
class CompensatoryLeaveRequestAggregate extends AggregateRoot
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

    private ?string $targetDate = null;

    private ?string $leaveType = null;

    private ?float $hours = null;

    private ?float $requestedDays = null;

    private ?int $requestedMinutes = null;

    /** 承認者(承認不要時の申請は申請者自身。申請前はnull)。 */
    private ?string $approverUserId = null;

    private ?string $reason = null;

    private ?string $requestGroupId = null;

    private ?string $workflowRequestId = null;

    public function request(
        string $userId,
        array $dates,
        string $leaveType,
        ?float $hours,
        float $requestedDays,
        ?int $requestedMinutes,
        string $approverUserId,
        ?string $reason,
        ?string $requestGroupId = null,
    ): self {
        if ($this->status !== self::STATUS_NONE) {
            throw new DomainRuleException('既に申請されている代休申請です。');
        }

        $dates = LeaveRequestDates::normalize($dates, $leaveType);

        $this->recordThat(new CompensatoryLeaveRequested(
            userId: $userId,
            targetDate: $dates[0],
            dates: $dates,
            leaveType: $leaveType,
            hours: $hours,
            requestedDays: $requestedDays,
            requestedMinutes: $requestedMinutes,
            approverUserId: $approverUserId,
            reason: $reason,
            requestGroupId: $requestGroupId,
        ));

        return $this;
    }

    /** 申請したワークフローを提出済みとして対応付ける(ワークフローの提出はWorkflow側のReactorが行う)。 */
    public function share(string $workflowRequestId): self
    {
        $this->assertStatus([self::STATUS_SUBMITTED], '申請中でない代休申請は提出できません。');

        $this->recordThat(new CompensatoryLeaveRequestShared(workflowRequestId: $workflowRequestId));

        return $this;
    }

    public function approve(?string $approvedByUserId): self
    {
        $this->assertStatus([self::STATUS_SUBMITTED], '申請中でない代休申請は承認できません。');

        $this->recordThat(new CompensatoryLeaveRequestApproved(
            approvedByUserId: $approvedByUserId,
            userId: $this->userId,
        ));

        return $this;
    }

    public function returnRequest(string $returnedByUserId, string $comment, bool $isRejection = false): self
    {
        $this->assertStatus([self::STATUS_SUBMITTED], '申請中でない代休申請は差し戻せません。');

        $this->recordThat(new CompensatoryLeaveRequestReturned(
            returnedByUserId: $returnedByUserId,
            comment: $comment,
            userId: $this->userId,
            isRejection: $isRejection,
        ));

        return $this;
    }

    public function cancel(string $cancelledByUserId, ?string $reason = null): self
    {
        $this->assertStatus(
            [self::STATUS_SUBMITTED, self::STATUS_APPROVED],
            '取消できない状態の代休申請です。',
        );

        $this->recordThat(new CompensatoryLeaveRequestCancelled(
            cancelledByUserId: $cancelledByUserId,
            userId: $this->userId,
            reason: $reason,
        ));

        return $this;
    }

    /**
     * 承認済みの代休の取消の申請を開始する。承認済みで、取消の申請中でなく、申請者本人であること。
     * 締められた日を含むかの判定は勤怠文脈のReactor(CompensatoryLeaveRequestCancellationRequestedを受ける)が行い、例外で拒否する。
     */
    public function requestCancellation(string $requestedByUserId, string $workflowRequestId, ?string $approverUserId, ?string $reason): self
    {
        $this->assertStatus([self::STATUS_APPROVED], '取消の申請ができるのは承認済みの代休申請だけです。');

        if ($this->userId !== $requestedByUserId) {
            throw new DomainRuleException('自分の代休申請のみ取消を申請できます。');
        }

        if ($this->cancellationPending) {
            throw new DomainRuleException('この代休申請は既に取消を申請中です。');
        }

        $this->recordThat(new CompensatoryLeaveRequestCancellationRequested(
            userId: $this->userId,
            workflowRequestId: $workflowRequestId,
            approverUserId: $approverUserId,
            reason: $reason,
        ));

        return $this;
    }

    /**
     * 取消の申請の承認: 取消の申請の終わり(approved)を記録し、続けて代休を取り消す(取消の理由は専用の文言)。
     * 残数の戻し・勤怠の解除は取消のイベントを受けた各文脈のReactorが行う。
     */
    public function approveCancellation(string $workflowRequestId, ?string $approvedByUserId): self
    {
        $this->assertCancellationPending($workflowRequestId);
        $this->assertStatus([self::STATUS_APPROVED], '承認済みでない代休申請は取消の申請の承認で取り消せません。');

        $this->recordThat(new CompensatoryLeaveRequestCancellationEnded(
            userId: $this->userId,
            workflowRequestId: $workflowRequestId,
            outcome: LeaveCancellationRequestStatus::APPROVED,
            endedByUserId: $approvedByUserId,
        ));

        return $this->cancel((string) ($approvedByUserId ?? $this->userId), LeaveCancellationRequestStatus::APPROVAL_CANCEL_REASON);
    }

    /**
     * 取消の申請の終わり(差戻し・取下げ)を記録する。代休申請の状態は変えない。
     * outcomeはreturned・cancelled(承認はapproveCancellation)。
     */
    public function endCancellationRequest(string $workflowRequestId, string $outcome, ?string $endedByUserId, bool $isRejection = false): self
    {
        if (! in_array($outcome, [LeaveCancellationRequestStatus::RETURNED, LeaveCancellationRequestStatus::CANCELLED], true)) {
            throw new DomainRuleException('取消の申請の終わりの種類が不正です。');
        }

        $this->assertCancellationPending($workflowRequestId);

        $this->recordThat(new CompensatoryLeaveRequestCancellationEnded(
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

    protected function applyCompensatoryLeaveRequested(CompensatoryLeaveRequested $event): void
    {
        $this->status = self::STATUS_SUBMITTED;
        $this->applyDetails(
            $event->userId,
            $event->days()[0],
            $event->leaveType,
            $event->hours,
            $event->requestedDays,
            $event->requestedMinutes,
            $event->approverUserId,
            $event->reason,
            $event->requestGroupId,
        );
    }

    protected function applyCompensatoryLeaveRequestShared(CompensatoryLeaveRequestShared $event): void
    {
        $this->workflowRequestId = $event->workflowRequestId;
    }

    protected function applyCompensatoryLeaveRequestApproved(CompensatoryLeaveRequestApproved $event): void
    {
        $this->status = self::STATUS_APPROVED;
    }

    protected function applyCompensatoryLeaveRequestReturned(CompensatoryLeaveRequestReturned $event): void
    {
        $this->status = self::STATUS_RETURNED;
    }

    protected function applyCompensatoryLeaveRequestResubmitted(CompensatoryLeaveRequestResubmitted $event): void
    {
        $this->status = self::STATUS_SUBMITTED;
    }

    protected function applyCompensatoryLeaveRequestCancelled(CompensatoryLeaveRequestCancelled $event): void
    {
        $this->status = self::STATUS_CANCELLED;
    }

    protected function applyCompensatoryLeaveRequestCancellationRequested(CompensatoryLeaveRequestCancellationRequested $event): void
    {
        $this->cancellationPending = true;
        $this->cancellationWorkflowRequestId = $event->workflowRequestId;
    }

    protected function applyCompensatoryLeaveRequestCancellationEnded(CompensatoryLeaveRequestCancellationEnded $event): void
    {
        $this->cancellationPending = false;
        $this->cancellationWorkflowRequestId = null;
    }

    private function applyDetails(
        string $userId,
        string $targetDate,
        string $leaveType,
        ?float $hours,
        float $requestedDays,
        ?int $requestedMinutes,
        string $approverUserId,
        ?string $reason,
        ?string $requestGroupId,
    ): void {
        $this->userId = $userId;
        $this->targetDate = $targetDate;
        $this->leaveType = $leaveType;
        $this->hours = $hours;
        $this->requestedDays = $requestedDays;
        $this->requestedMinutes = $requestedMinutes;
        $this->approverUserId = $approverUserId;
        $this->reason = $reason;
        $this->requestGroupId = $requestGroupId;
    }
}
