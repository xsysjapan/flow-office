import { useState } from 'react'
import { ErrorMessage } from '../ErrorMessage/ErrorMessage'
import { LeaveCancelDialog, type LeaveKind } from '../LeaveCancelDialog/LeaveCancelDialog'
import { LoadingState } from '../LoadingState/LoadingState'
import { ResubmissionBanner } from '../ResubmissionBanner/ResubmissionBanner'
import { useSearchParamsKeepingBackState } from '../../navigation/backState'
import { useMyLeaveRequestLookup, type MyLeaveRequest } from '../../hooks/useLeaveRequestLookup'
import { cancelRequestUnavailableReason } from '../../utils/leaveCancel'
import { CANCEL_REQUEST_PARAM } from '../../utils/resubmission'
import { formatLeavePeriod, leaveDatesOf } from '../../utils/leaveDates'

export interface LeaveCancelFromResubmissionProps {
  kind: LeaveKind
  /** 休暇の名前(例: 有給休暇)。 */
  leaveName: string
  /** 休暇の申請ごとに名前を変えたいとき(特別休暇の種別名など)。省略時は leaveName。 */
  leaveNameOf?: (request: MyLeaveRequest) => string
  /** その休暇の種類の承認の設定(公開の設定の *_requires_approval)。 */
  approvalRequired: boolean
}

/**
 * 差し戻された取消の申請の「申請し直す」で来たとき(`?cancelRequest=&reason=&approver=`)、対象の休暇の
 * 取消のダイアログを初期値付きで開く。取消の申請に`resubmission_of`は持たせない(新しいワークフロー)。
 * 元の休暇が取消できない状態のときはダイアログを開かず、画面上部に理由を出す。
 */
export function LeaveCancelFromResubmission({ kind, leaveName, leaveNameOf, approvalRequired }: LeaveCancelFromResubmissionProps) {
  const [searchParams, setSearchParams] = useSearchParamsKeepingBackState()
  const requestId = searchParams.get(CANCEL_REQUEST_PARAM)
  const { data: request, isLoading, error } = useMyLeaveRequestLookup(kind, requestId)
  const [open, setOpen] = useState(true)

  if (!requestId) return null
  if (isLoading) return <LoadingState />
  if (error) return <ErrorMessage error={error} fallback="元の休暇の申請の取得に失敗しました。" />

  const clearParams = () =>
    setSearchParams(
      (prev) => {
        const next = new URLSearchParams(prev)
        next.delete(CANCEL_REQUEST_PARAM)
        next.delete('reason')
        next.delete('approver')
        return next
      },
      { replace: true },
    )

  const unavailable = request ? cancelRequestUnavailableReason(request, approvalRequired) : '元の休暇の申請が見つかりません。'
  if (!request || unavailable) {
    return (
      <div className="flex flex-col gap-2">
        <ResubmissionBanner />
        <div role="alert" className="rounded-md border border-warning/40 bg-warning/10 p-3 text-sm text-foreground">
          {unavailable}
        </div>
      </div>
    )
  }

  return (
    <>
      <ResubmissionBanner />
      <LeaveCancelDialog
        kind={kind}
        requestId={request.id}
        mode="request"
        periodLabel={formatLeavePeriod(leaveDatesOf(request))}
        leaveName={leaveNameOf?.(request) ?? leaveName}
        open={open}
        onOpenChange={(next) => {
          setOpen(next)
          if (!next) clearParams()
        }}
        onDone={clearParams}
        initialApproverUserId={searchParams.get('approver') ?? undefined}
        initialReason={searchParams.get('reason') ?? undefined}
      />
    </>
  )
}
