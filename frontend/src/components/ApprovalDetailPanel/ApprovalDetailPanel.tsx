import { useState } from 'react'
import type { WorkflowRequest } from '../../api/types'
import { fieldErrors } from '../../utils/fieldErrors'
import { workflowRequestStatusLabel } from '../../utils/statusLabels'
import { WorkflowRequestFormDataView } from '../WorkflowRequestFormDataView/WorkflowRequestFormDataView'
import { WorkflowRequestSubjectDetail } from '../WorkflowRequestSubjectDetail/WorkflowRequestSubjectDetail'
import { AttachmentPanel } from '../AttachmentPanel/AttachmentPanel'
import { Badge } from '../Badge/Badge'
import { Button } from '../Button/Button'
import { ConfirmActionDialog } from '../ConfirmActionDialog/ConfirmActionDialog'
import { ErrorMessage } from '../ErrorMessage/ErrorMessage'
import { FormField } from '../FormField/FormField'
import { Input } from '../ui/input'
import { Separator } from '../ui/separator'

function SectionHeading({ children }: { children: string }) {
  return <h3 className="text-sm font-semibold text-foreground">{children}</h3>
}

/** その申請(subject_type)が現時点で承認・差戻しできる状態かどうか。 */
function isActionable(request: WorkflowRequest): boolean {
  if (request.subject_type === 'attendance_month') {
    return request.subject?.type === 'attendance_month' && request.subject.status === 'submitted'
  }
  if (request.subject_type === 'expense_claim') {
    return request.subject?.type === 'expense_claim' && request.subject.status === 'in_review'
  }
  if (request.subject_type === 'paid_leave_request') {
    return request.subject?.type === 'paid_leave_request' && request.subject.status === 'submitted'
  }
  if (request.subject_type === 'special_leave_request') {
    return request.subject?.type === 'special_leave_request' && request.subject.status === 'submitted'
  }
  if (request.subject_type === 'shift_swap_request') {
    return request.subject?.type === 'shift_swap_request' && request.subject.status === 'submitted'
  }
  if (request.subject_type === 'compensatory_leave_request') {
    return request.subject?.type === 'compensatory_leave_request' && request.subject.status === 'submitted'
  }
  return request.status === 'submitted'
}

function WorkflowRequestSubjectView({ request }: { request: WorkflowRequest }) {
  const { label, tone } = workflowRequestStatusLabel(request.status)

  return (
    <div className="flex flex-col gap-4">
      <div className="flex items-center gap-2">
        <Badge tone={tone}>{label}</Badge>
        {request.request_type?.name && <span className="text-sm text-muted-foreground">{request.request_type.name}</span>}
      </div>
      {(request.request_type?.form_schema.length ?? 0) > 0 ? (
        <WorkflowRequestFormDataView request={request} />
      ) : (
        <div className="flex flex-col gap-2">
          <SectionHeading>申請内容</SectionHeading>
          <p className="text-sm text-muted-foreground">申請内容はありません。</p>
        </div>
      )}
      <div className="flex flex-col gap-2">
        <SectionHeading>添付ファイル</SectionHeading>
        <AttachmentPanel ownerType="workflow_request" ownerId={request.id} readOnly />
      </div>
    </div>
  )
}

export interface ApprovalDetailPanelProps {
  request: WorkflowRequest
  approveIsPending?: boolean
  returnIsPending?: boolean
  rejectIsPending?: boolean
  actionError?: Error | null
  onApprove: () => void
  onReturn: (comment: string) => void
  /** 却下。失敗時はPromiseをrejectし、ダイアログは開いたままエラーを出す。 */
  onReject: (reason: string) => Promise<unknown>
}

/**
 * 統合承認画面の詳細パネル。`request.subject_type`(null/attendance_month/expense_claim/
 * paid_leave_request/special_leave_request)に応じて表示内容(汎用申請のform_data・月次勤怠の
 * 日別内訳・経費精算の明細・有給/特別休暇申請の内容)を切り替える。
 * 承認・差戻しの実際のAPI呼び出し(対象ドメインへの振り分け)は呼び出し側
 * (hooks/useApprovals)に委ね、このコンポーネントは表示とコールバック呼び出しのみを行う。
 */
export function ApprovalDetailPanel({
  request,
  approveIsPending = false,
  returnIsPending = false,
  rejectIsPending = false,
  actionError,
  onApprove,
  onReturn,
  onReject,
}: ApprovalDetailPanelProps) {
  const [comment, setComment] = useState('')
  const [rejectReason, setRejectReason] = useState('')
  const [rejectError, setRejectError] = useState<Error | null>(null)
  const [rejectReasonError, setRejectReasonError] = useState<string | null>(null)
  const actionable = isActionable(request)
  /** 却下は、アプリ利用の依頼(mcp_client)以外の操作できる申請で使える(詳細画面WorkflowRequestDetailPageと同じ条件。
   *  変更セット`20261224-rejection-final-state`・論点2)。 */
  const canReject = actionable && request.subject_type !== 'mcp_client'
  // 差戻しコメントの入力は操作できる状態のときだけ描く。
  const { of, rest } = fieldErrors(actionError, actionable ? ['comment'] : [])
  const rejectErrors = fieldErrors(rejectError, canReject ? ['reason'] : [])

  return (
    <div className="flex flex-col gap-6">
      {rest != null && <ErrorMessage error={rest} />}

      <dl className="grid grid-cols-[auto_1fr] gap-x-3 gap-y-1.5 text-sm">
        <dt className="font-medium text-muted-foreground">申請者</dt>
        <dd className="text-foreground">{request.applicant?.name}</dd>
        <dt className="font-medium text-muted-foreground">承認者</dt>
        <dd className="text-foreground">{request.approver?.name ?? '未指定'}</dd>
      </dl>

      {request.subject_type ? (
        <WorkflowRequestSubjectDetail request={request} />
      ) : (
        <WorkflowRequestSubjectView request={request} />
      )}

      <Separator />

      {actionable ? (
        <div className="flex flex-wrap items-center gap-3">
          <Button isLoading={approveIsPending} onClick={onApprove}>
            承認する
          </Button>
          <div className="flex flex-col gap-1">
            <div className="flex items-center gap-2">
              <Input placeholder="差戻しコメント" value={comment} onChange={(e) => setComment(e.target.value)} />
              <Button variant="secondary" isLoading={returnIsPending} disabled={!comment} onClick={() => onReturn(comment)}>
                差戻す
              </Button>
              {canReject && (
                <ConfirmActionDialog
                  triggerLabel="却下"
                  triggerVariant="danger"
                  title={`「${request.title}」を却下しますか?`}
                  description="却下すると、この申請は終了します。申請者は、内容を直して、「申請し直す」から新しい申請を出せます。直してほしい場合は、差戻しを使ってください。"
                  confirmLabel="却下する"
                  isPending={rejectIsPending}
                  error={rejectErrors.rest}
                  onOpenChange={(open) => {
                    if (open) {
                      setRejectError(null)
                      setRejectReasonError(null)
                    }
                  }}
                  onConfirm={async () => {
                    if (!rejectReason) {
                      setRejectError(null)
                      setRejectReasonError('却下理由を入力してください。')
                      throw new Error('却下理由を入力してください。')
                    }
                    setRejectError(null)
                    setRejectReasonError(null)
                    try {
                      await onReject(rejectReason)
                      setRejectReason('')
                    } catch (e) {
                      setRejectError(e as Error)
                      throw e
                    }
                  }}
                >
                  <FormField
                    label="却下理由"
                    htmlFor="approval-reject-reason"
                    required
                    error={rejectReasonError ?? rejectErrors.of('reason')}
                  >
                    <Input
                      id="approval-reject-reason"
                      placeholder="却下理由"
                      value={rejectReason}
                      onChange={(e) => setRejectReason(e.target.value)}
                    />
                  </FormField>
                </ConfirmActionDialog>
              )}
            </div>
            {of('comment') && <p className="text-xs text-destructive">{of('comment')}</p>}
          </div>
        </div>
      ) : (
        <p className="text-sm text-muted-foreground">この申請は現在操作できません。</p>
      )}
    </div>
  )
}
