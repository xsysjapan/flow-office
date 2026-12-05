import { useState } from 'react'
import { useCancelCompensatoryLeaveRequest, useRequestCompensatoryLeaveCancellation } from '../../hooks/useCompensatoryLeave'
import { useCancelPaidLeaveRequest, useRequestPaidLeaveCancellation } from '../../hooks/usePaidLeave'
import { useCancelSpecialLeaveRequest, useRequestSpecialLeaveCancellation } from '../../hooks/useSpecialLeave'
import { notify } from '../../lib/notify'
import { ConfirmActionDialog } from '../ConfirmActionDialog/ConfirmActionDialog'
import { FormField } from '../FormField/FormField'
import { Input } from '../ui/input'
import { ApproverPicker } from '../ApproverPicker/ApproverPicker'
import { fieldErrorOf, nonFieldError } from '../../utils/fieldErrors'
import { type LeaveCancelMode } from '../../utils/leaveCancel'

export type LeaveKind = 'paid' | 'special' | 'compensatory'

export interface LeaveCancelDialogProps {
  kind: LeaveKind
  /** 休暇の申請のID。 */
  requestId: string
  mode: LeaveCancelMode
  /** 確認文に出す期間(例: 2026-08-10〜2026-08-12(3日))。省略すると休暇の名前だけで出す。 */
  periodLabel?: string
  /** 休暇の名前(例: 有給休暇・特別休暇(慶弔・全休))。 */
  leaveName: string
  open: boolean
  onOpenChange: (open: boolean) => void
  /** 取消・取消の申請・取り下げが成功したとき(一覧の再取得など)。 */
  onDone?: () => void
  /** 取消の申請の承認者の初期値(差し戻された取消の申請の「申請し直す」から開くとき)。 */
  initialApproverUserId?: string
  /** 取消の申請の理由の初期値(同上)。 */
  initialReason?: string
}

/**
 * 休暇の取消の確認(制御モード)。承認が必要な設定の承認済みの休暇は、承認者を選んで取消を申請する
 * (SKILL.md §2.12 の確認 Dialog。承認者の選択は休暇の申請の画面と同じ ApproverPicker)。
 * 422(承認が必要な休暇を直接取り消す・取消の申請中・締められた日を含む等)は Dialog の error に出す。
 */
export function LeaveCancelDialog({
  kind,
  requestId,
  mode,
  periodLabel,
  leaveName,
  open,
  onOpenChange,
  onDone,
  initialApproverUserId,
  initialReason,
}: LeaveCancelDialogProps) {
  const cancelPaid = useCancelPaidLeaveRequest()
  const cancelSpecial = useCancelSpecialLeaveRequest()
  const cancelCompensatory = useCancelCompensatoryLeaveRequest()
  const requestPaid = useRequestPaidLeaveCancellation()
  const requestSpecial = useRequestSpecialLeaveCancellation()
  const requestCompensatory = useRequestCompensatoryLeaveCancellation()
  const [approverUserId, setApproverUserId] = useState<string | undefined>(initialApproverUserId)
  const [reason, setReason] = useState(initialReason ?? '')

  const cancel = kind === 'special' ? cancelSpecial : kind === 'compensatory' ? cancelCompensatory : cancelPaid
  const requestCancellation = kind === 'special' ? requestSpecial : kind === 'compensatory' ? requestCompensatory : requestPaid
  const active = mode === 'request' ? requestCancellation : cancel

  // 承認者欄・理由欄を描く(取消の申請)ときだけ、それぞれの422を欄の下に出す。残りは Dialog 全体のエラーに出す。
  const approverError = mode === 'request' ? fieldErrorOf(active.error, 'approver_user_id') : undefined
  const reasonError = mode === 'request' ? fieldErrorOf(active.error, 'reason') : undefined
  const rest = nonFieldError(active.error, mode === 'request' ? ['approver_user_id', 'reason'] : [])

  const target = periodLabel ? `${periodLabel}の${leaveName}` : leaveName

  const handleOpenChange = (next: boolean) => {
    if (!next) {
      cancelPaid.reset()
      cancelSpecial.reset()
      cancelCompensatory.reset()
      requestPaid.reset()
      requestSpecial.reset()
      requestCompensatory.reset()
      setApproverUserId(initialApproverUserId)
      setReason(initialReason ?? '')
    }
    onOpenChange(next)
  }

  const handleConfirm = async () => {
    if (mode === 'request') {
      if (!approverUserId) return
      await requestCancellation.mutateAsync({ id: requestId, approver_user_id: approverUserId, reason: reason || undefined })
      notify.success(`${target}の取消を申請しました`)
    } else {
      await cancel.mutateAsync(requestId)
      notify.success(`${target}を取り消しました`)
    }
    onDone?.()
  }

  const title = mode === 'request' ? `${target}の取消を申請します。` : `${target}を取り消しますか?`
  const description =
    mode === 'request'
      ? '承認されると休暇が取り消され、消化した残数が戻ります。'
      : mode === 'withdraw'
        ? '取り消すと、承認の依頼も取り消されます。'
        : '取り消すと、消化した残数が戻ります。'

  return (
    <ConfirmActionDialog
      open={open}
      onOpenChange={handleOpenChange}
      title={title}
      description={description}
      confirmLabel={mode === 'request' ? '取消を申請する' : '取り消す'}
      confirmVariant={mode === 'request' ? 'primary' : 'danger'}
      confirmDisabled={mode === 'request' && !approverUserId}
      isPending={active.isPending}
      error={rest ?? undefined}
      onConfirm={handleConfirm}
    >
      {mode === 'request' && (
        <div className="flex flex-col gap-3">
          <FormField label="承認者" htmlFor={`leave-cancel-approver-${requestId}`} required error={approverError}>
            <ApproverPicker id={`leave-cancel-approver-${requestId}`} value={approverUserId} onChange={setApproverUserId} />
          </FormField>
          <FormField label="理由(任意)" htmlFor={`leave-cancel-reason-${requestId}`} error={reasonError}>
            <Input id={`leave-cancel-reason-${requestId}`} value={reason} onChange={(e) => setReason(e.target.value)} />
          </FormField>
          {!approverUserId && <p className="text-xs text-muted-foreground">承認者を選択してください。</p>}
        </div>
      )}
    </ConfirmActionDialog>
  )
}
