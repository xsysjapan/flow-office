<?php

namespace App\Domain\Leave\Support;

/**
 * 承認済みの休暇の取消の申請(段階③c)の状態の値。休暇の3種で共通。
 * 取消の申請の終わり(`*.cancellation_ended`)のoutcomeは approved / returned / cancelled。
 * 休暇の申請の読み取り側の cancellation_status(submitted + 終わりのoutcome)と同じ値を使う。
 */
final class LeaveCancellationRequestStatus
{
    public const SUBMITTED = 'submitted';

    public const APPROVED = 'approved';

    public const RETURNED = 'returned';

    public const CANCELLED = 'cancelled';

    /** 取消の申請の承認による休暇の取消の理由(承認の連鎖で休暇の集約が記録する)。 */
    public const APPROVAL_CANCEL_REASON = '取消の申請の承認による取消';

    /**
     * 休暇の申請のAPI応答の cancellation(取消の申請の最新)。取消の申請が無ければnull。
     *
     * @return array{workflow_request_id: string, status: string|null, is_rejection: bool}|null
     */
    public static function summary(?string $workflowRequestId, ?string $status, bool $isRejection = false): ?array
    {
        if ($workflowRequestId === null) {
            return null;
        }

        return ['workflow_request_id' => $workflowRequestId, 'status' => $status, 'is_rejection' => $isRejection];
    }

    /** @return list<string> 取消の申請の終わりのoutcomeとして使える値 */
    public static function endedOutcomes(): array
    {
        return [self::APPROVED, self::RETURNED, self::CANCELLED];
    }
}
