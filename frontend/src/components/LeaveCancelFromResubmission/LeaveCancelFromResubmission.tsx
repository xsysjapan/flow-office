import { useState } from 'react'
import { ErrorMessage } from '../ErrorMessage/ErrorMessage'
import { LeaveCancelDialog, type LeaveKind } from '../LeaveCancelDialog/LeaveCancelDialog'
import { LoadingState } from '../LoadingState/LoadingState'
import { ResubmissionBanner } from '../ResubmissionBanner/ResubmissionBanner'
import { useSearchParamsKeepingBackState } from '../../navigation/backState'
import { useMyLeaveRequestLookup, type MyLeaveRequest } from '../../hooks/useLeaveRequestLookup'
import { cancelRequestUnavailableReason } from '../../utils/leaveCancel'
import { CANCEL_REQUEST_PARAM, rejectedOriginOf } from '../../utils/resubmission'
import { useWorkflowRequest } from '../../hooks/useWorkflowRequests'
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
 * 取消の申請が却下されたもの(`cancellation.is_rejection`)のときは、その申請の却下理由を画面上部に出す。
 */
export function LeaveCancelFromResubmission({ kind, leaveName, leaveNameOf, approvalRequired }: LeaveCancelFromResubmissionProps) {
  const [searchParams, setSearchParams] = useSearchParamsKeepingBackState()
  const requestId = searchParams.get(CANCEL_REQUEST_PARAM)
  const { data: request, isLoading, error } = useMyLeaveRequestLookup(kind, requestId)
  const [open, setOpen] = useState(true)
  // 却下された取消の申請のときだけ、その申請を取得して却下理由・却下者・日時を出す(それ以外は取得しない)。
  const cancellation = request?.cancellation
  const rejectedCancellationId = cancellation?.is_rejection === true ? cancellation.workflow_request_id : ''
  const rejectedCancellation = useWorkflowRequest(rejectedCancellationId)

  if (!requestId) return null
  if (isLoading) return <LoadingState />
  if (error) return <ErrorMessage error={error} fallback="元の休暇の申請の取得に失敗しました。" />
  if (rejectedCancellationId && rejectedCancellation.isLoading) return <LoadingState />
  if (rejectedCancellationId && rejectedCancellation.error) {
    return <ErrorMessage error={rejectedCancellation.error} fallback="前回の却下理由の取得に失敗しました。" />
  }

  // 却下された取消の申請は「却下された申請を元にしています」と前回の却下理由を出す。取消の申請がなければ従来の表示。
  const rejected = rejectedCancellationId
    ? (rejectedOriginOf(rejectedCancellation.data) ?? { reason: null, rejectedByName: null, rejectedAt: null })
    : undefined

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
        <ResubmissionBanner rejected={rejected} />
        <div role="alert" className="rounded-md border border-warning/40 bg-warning/10 p-3 text-sm text-foreground">
          {unavailable}
        </div>
      </div>
    )
  }

  return (
    <>
      <ResubmissionBanner rejected={rejected} />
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
