import { useState } from 'react'
import { Link } from 'react-router-dom'
import type { LeaveCancellation } from '../../api/types'
import { useForwardState } from '../../navigation/backState'
import { Button } from '../Button/Button'
import { LeaveCancelDialog, type LeaveKind } from '../LeaveCancelDialog/LeaveCancelDialog'
import { leaveCancelMode } from '../../utils/leaveCancel'

export interface LeaveCancelActionProps {
  kind: LeaveKind
  requestId: string
  /** 承認済みの休暇だけを扱う(申請中の取り下げ・差戻しは呼び出し側)。 */
  periodLabel: string
  leaveName: string
  /** その休暇の種類の承認の設定(公開の設定の *_requires_approval)。 */
  approvalRequired: boolean
  cancellation?: LeaveCancellation | null
}

/**
 * 承認済みの休暇の申請一覧の行の取消の操作。承認不要なら「取り消す」(確認)、承認が必要なら「取消を申請する」
 * (承認者を選ぶ Dialog)。取消の申請中は「取消を申請中」と出して操作を出さない(取消の申請の取り下げは
 * 申請詳細のワークフローの取消)。
 */
export function LeaveCancelAction({ kind, requestId, periodLabel, leaveName, approvalRequired, cancellation }: LeaveCancelActionProps) {
  const forwardState = useForwardState()
  const [open, setOpen] = useState(false)

  if (cancellation?.status === 'submitted') {
    return (
      <div className="flex flex-wrap items-center gap-2 text-xs text-muted-foreground">
        <span>取消を申請中</span>
        <Button asChild variant="secondary">
          <Link to={`/requests/${cancellation.workflow_request_id}`} state={forwardState}>申請詳細を開く</Link>
        </Button>
      </div>
    )
  }

  const mode = leaveCancelMode('approved', approvalRequired)

  return (
    <>
      <Button variant="secondary" onClick={() => setOpen(true)}>
        {mode === 'request' ? '取消を申請する' : '取り消す'}
      </Button>
      <LeaveCancelDialog
        kind={kind}
        requestId={requestId}
        mode={mode}
        periodLabel={periodLabel}
        leaveName={leaveName}
        open={open}
        onOpenChange={setOpen}
      />
    </>
  )
}
