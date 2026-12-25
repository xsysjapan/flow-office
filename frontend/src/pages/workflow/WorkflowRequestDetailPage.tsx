import { useState } from 'react'
import { Link, useNavigate, useParams } from 'react-router-dom'
import { ApiError } from '../../api/client'
import { useAuth } from '../../auth/useAuth'
import { AttachmentPanel } from '../../components/AttachmentPanel/AttachmentPanel'
import { BackLink } from '../../components/BackLink/BackLink'
import { Badge } from '../../components/Badge/Badge'
import { Button } from '../../components/Button/Button'
import { Card } from '../../components/Card/Card'
import { ConfirmActionDialog } from '../../components/ConfirmActionDialog/ConfirmActionDialog'
import { ErrorMessage } from '../../components/ErrorMessage/ErrorMessage'
import { FormField } from '../../components/FormField/FormField'
import { LoadingState } from '../../components/LoadingState/LoadingState'
import { PermissionDenied } from '../../components/PermissionDenied/PermissionDenied'
import { Input } from '../../components/ui/input'
import { Separator } from '../../components/ui/separator'
import { WorkflowRequestFormDataView } from '../../components/WorkflowRequestFormDataView/WorkflowRequestFormDataView'
import { WorkflowRequestSubjectDetail } from '../../components/WorkflowRequestSubjectDetail/WorkflowRequestSubjectDetail'
import { useForwardState } from '../../navigation/backState'
import { useAsset } from '../../hooks/useAsset'
import { notify } from '../../lib/notify'
import { fieldErrors } from '../../utils/fieldErrors'
import {
  useApproveWorkflowRequest,
  useCancelWorkflowRequest,
  useRejectWorkflowRequest,
  useResubmitDraftWorkflowRequest,
  useReturnWorkflowRequest,
  useSubmitWorkflowRequest,
  useWorkflowRequest,
  useWorkflowRequestHistory,
} from '../../hooks/useWorkflowRequests'
import { canResubmit, resubmissionPath } from '../../utils/resubmission'
import { workflowRequestHistoryActionLabel, workflowRequestStatusLabel } from '../../utils/statusLabels'

function formatDateTime(value: string): string {
  return new Date(value).toLocaleString('ja-JP', { dateStyle: 'medium', timeStyle: 'short' })
}

function SectionHeading({ children }: { children: string }) {
  return <h3 className="text-sm font-semibold text-foreground">{children}</h3>
}

/**
 * 備品貸出申請(request_type=asset_loan)はsubject_type/subjectを持たない
 * (spec論点2: 専用Aggregate/ポリモーフィック連携を持たないただのデータ)ため、
 * form_data.asset_idから資産名・管理番号を解決して表示する(UC-C相当)。
 */
function AssetLoanRequestSubjectView({ assetId }: { assetId: string }) {
  const forwardState = useForwardState()
  const { data: asset, isLoading } = useAsset(assetId)

  if (isLoading) return <p className="text-sm text-muted-foreground">対象備品を確認しています…</p>
  if (!asset) return <p className="text-sm text-muted-foreground">対象備品(id: {assetId})が見つかりません。</p>

  return (
    <p className="text-sm text-foreground">
      対象備品:{' '}
      <Link to={`/assets/${asset.id}`} state={forwardState} className="text-primary hover:underline">
        {asset.name}({asset.asset_no})
      </Link>
    </p>
  )
}

/**
 * UC-W002〜UC-W005: 申請の詳細確認・提出・承認・差戻し・取消。
 */
export function WorkflowRequestDetailPage() {
  const { id } = useParams<{ id: string }>()
  const requestId = id ?? ''
  const { user } = useAuth()
  const { data: request, isLoading, error } = useWorkflowRequest(requestId)

  const navigate = useNavigate()
  const submitRequest = useSubmitWorkflowRequest()
  const resubmitDraft = useResubmitDraftWorkflowRequest()
  const approveRequest = useApproveWorkflowRequest()
  const returnRequest = useReturnWorkflowRequest()
  const cancelRequest = useCancelWorkflowRequest()
  const rejectRequest = useRejectWorkflowRequest()

  const { data: history, isLoading: isLoadingHistory } = useWorkflowRequestHistory(requestId)

  const [comment, setComment] = useState('')
  const [reason, setReason] = useState('')
  const [cancelError, setCancelError] = useState<Error | null>(null)
  const [cancelReasonError, setCancelReasonError] = useState<string | null>(null)
  const [rejectReason, setRejectReason] = useState('')
  const [rejectError, setRejectError] = useState<Error | null>(null)
  const [rejectReasonError, setRejectReasonError] = useState<string | null>(null)
  const [approveOpen, setApproveOpen] = useState(false)

  if (isLoading) return <LoadingState />
  if (error) {
    if (error instanceof ApiError && error.status === 403) return <PermissionDenied />
    return <ErrorMessage error={error} fallback="申請の取得に失敗しました。" />
  }
  if (!request) return null

  const submitErrors = fieldErrors(submitRequest.error, [])
  const resubmitErrors = fieldErrors(resubmitDraft.error, [])
  const cancelErrors = fieldErrors(cancelError, ['reason'])
  const returnErrors = fieldErrors(returnRequest.error, ['comment'])
  const rejectErrors = fieldErrors(rejectError, ['reason'])
  const { label, tone } = workflowRequestStatusLabel(request.status)
  const isApplicant = user?.id === request.applicant?.id
  const isApprover = user?.id === request.approver?.id
  /** 却下は、アプリ利用の依頼(mcp_client)以外の全申請で使える(変更セット`20261224-rejection-final-state`)。
   *  業務側のある申請(休暇・振替・月次勤怠・経費)でも、却下されると業務側は差戻しと同じ結果になる。
   *  MCP認定の依頼は画面から却下しない(論点2。従来どおり差戻しのみ)。 */
  const canReject = request.subject_type !== 'mcp_client'
  /** 月次勤怠申請(attendance_month)の取消(取り下げ)は専用権限attendance.submission_revoke
   *  で個別に管理する(承認と別系列の権限。docs/07-usecases-attendance.md UC-A010参照)。
   *  他のsubject_type(経費精算・有給等)は申請者本人であれば従来通り取消可能。 */
  const canCancel =
    request.subject_type !== 'attendance_month' ||
    (user?.effective_permissions?.includes('attendance.submission_revoke') ?? false)

  /** 備品貸出申請の対象備品欄(AssetLoanRequestSubjectView)を出すかどうか。出すときは「申請内容」見出しを
   *  その欄が持つため、汎用の申請内容(WorkflowRequestFormDataView)側の見出しは出さない。 */
  const showAssetLoanSubject =
    request.request_type?.code === 'asset_loan' && typeof request.form_data.asset_id === 'string'

  /** 取消は元に戻せない操作(SKILL.md §2.12)のため、確認ダイアログ(ConfirmActionDialog)を
   *  経由させる。理由未入力の場合はダイアログを開いたまま留める。 */
  async function handleCancel() {
    if (!reason) {
      setCancelError(null)
      setCancelReasonError('取消理由を入力してください。')
      throw new Error('取消理由を入力してください。')
    }
    setCancelError(null)
    setCancelReasonError(null)
    try {
      await cancelRequest.mutateAsync({ id: requestId, reason })
      setReason('')
      notify.success('申請を取り消しました')
    } catch (e) {
      setCancelError(e as Error)
      throw e
    }
  }

  return (
    <div className="flex flex-col gap-4">
      <BackLink />

      <Card title={request.title} actions={<Badge tone={tone}>{label}</Badge>}>
        <div className="flex flex-col gap-6">
        <dl className="grid grid-cols-[auto_1fr] gap-x-3 gap-y-1.5 text-sm">
          <dt className="font-medium text-muted-foreground">申請種別</dt>
          <dd className="text-foreground">{request.request_type?.name}</dd>
          <dt className="font-medium text-muted-foreground">申請者</dt>
          <dd className="text-foreground">{request.applicant?.name}</dd>
          <dt className="font-medium text-muted-foreground">承認者</dt>
          <dd className="text-foreground">{request.approver?.name ?? '未指定'}</dd>
        </dl>

        {request.resubmission_returned && (
          <div className="rounded-md border border-warning/40 bg-warning/10 p-3 text-sm text-foreground">
            <p className="font-medium">前回の差戻しの理由</p>
            <p>{request.resubmission_returned.comment ?? '(コメントなし)'}</p>
            <p className="text-xs text-muted-foreground">
              {request.resubmission_returned.returned_by?.name ?? '承認者'}
              {request.resubmission_returned.returned_at ? `・${formatDateTime(request.resubmission_returned.returned_at)}` : ''}
              {request.resubmission_of && (
                <>
                  {' '}
                  <Link to={`/requests/${request.resubmission_of}`} className="text-primary hover:underline">
                    前回の申請を開く
                  </Link>
                </>
              )}
            </p>
          </div>
        )}

        {request.resubmission_rejected && (
          <div className="rounded-md border border-warning/40 bg-warning/10 p-3 text-sm text-foreground">
            <p className="font-medium">前の申請の却下理由</p>
            <p>{request.resubmission_rejected.reason ?? '(理由なし)'}</p>
            <p className="text-xs text-muted-foreground">
              {request.resubmission_rejected.rejected_by?.name ?? '承認者'}
              {request.resubmission_rejected.rejected_at ? `・${formatDateTime(request.resubmission_rejected.rejected_at)}` : ''}
              {request.resubmission_of && (
                <>
                  {' '}
                  <Link to={`/requests/${request.resubmission_of}`} className="text-primary hover:underline">
                    前回の申請を開く
                  </Link>
                </>
              )}
            </p>
          </div>
        )}

        {request.status === 'returned' && (
          <div className="rounded-md border border-warning/40 bg-warning/10 p-3 text-sm text-foreground">
            差し戻された申請は、提出も取消もできません。「申請し直す」から新しい申請を作成してください。
          </div>
        )}

        {request.status === 'rejected' && (
          <div className="rounded-md border border-warning/40 bg-warning/10 p-3 text-sm text-foreground">
            {isApplicant
              ? 'この申請は終了しています。「申請し直す」から、新しい申請を作成できます。'
              : 'この申請は却下され、終了しています。'}
          </div>
        )}

        {request.status === 'rejected' && request.rejection_reason && (
          <div className="rounded-md border border-destructive/40 bg-destructive/10 p-3 text-sm text-foreground">
            却下理由: {request.rejection_reason}
          </div>
        )}

        {request.subject_type && (
          <div className="flex flex-col gap-2">
            <SectionHeading>申請内容</SectionHeading>
            {/* 有給・代休・特別休暇・振替休日・経費精算・月次勤怠の申請内容(対象日・日数・
                金額・理由等)を、承認画面(ApprovalsPage/ApprovalDetailPanel)と同じ見た目で
                添付資料的に表示する。承認・却下等の操作は持たない読み取り専用ブロック。 */}
            <WorkflowRequestSubjectDetail request={request} />
          </div>
        )}

        {showAssetLoanSubject && typeof request.form_data.asset_id === 'string' && (
          <div className="flex flex-col gap-2">
            <SectionHeading>申請内容</SectionHeading>
            <AssetLoanRequestSubjectView assetId={request.form_data.asset_id} />
          </div>
        )}

        {/* 専用の申請内容欄を持つ申請(subject_typeあり)は、その欄が論理名で表示済みのため入力内容欄を出さない。
            汎用申請は申請種別のform_schemaのlabel(日本語名)で申請内容として表示する(form_schema外のキーは出さない)。 */}
        {!request.subject_type && (
          <WorkflowRequestFormDataView request={request} showHeading={!showAssetLoanSubject} />
        )}

        <div className="flex flex-col gap-2">
          <SectionHeading>添付ファイル</SectionHeading>
          <AttachmentPanel ownerType="workflow_request" ownerId={requestId} />
        </div>

        <div className="flex flex-col gap-2">
          <SectionHeading>履歴</SectionHeading>
          {isLoadingHistory ? (
            <LoadingState />
          ) : (
            <ul className="flex flex-col gap-1" aria-label="履歴">
              {history?.map((entry) => (
                <li key={entry.id} className="flex gap-3 text-sm">
                  <span className="min-w-[10rem] text-muted-foreground">{formatDateTime(entry.occurred_at)}</span>
                  <span className="text-foreground">
                    {workflowRequestHistoryActionLabel(entry.action)}
                    {entry.comment ? `: ${entry.comment}` : ''}
                  </span>
                </li>
              ))}
            </ul>
          )}
        </div>

        <Separator />

        {/* Pattern exception: 承認/差戻し/取消/提出をここに直接配置する(SKILL.md §2.4は本来
            Primary CTAを右上、低頻度操作をOverflowへ集約するとしている)。
            Reason: これらはこの画面の主目的そのものである操作(§2.3が挙げる「一覧の主目的
            そのものである操作は行内に直接置いてよい」という例外と同種)であり、対象データ
            (入力内容・履歴)を確認した直後に選べる位置に置く方がFittsの法則的にも妥当なため、
            Detail Page下部への直置きを維持する。 */}
        <div className="flex flex-wrap items-center gap-3">
          {isApplicant && request.status === 'returned' && !canResubmit(request) && (
            <p className="text-sm text-muted-foreground">再度依頼するには、AI連携の許可画面から接続をやり直してください。</p>
          )}

          {isApplicant && canResubmit(request) && (
            <div className="flex flex-col gap-2">
              <Button
                isLoading={resubmitDraft.isPending}
                onClick={() => {
                  // 全ての種類は、元の内容を入れた新規申請の画面(取消は対象の休暇の画面の取消ダイアログ)へ遷移する。
                  // 専用の画面を持たない備品の貸出だけ、元の内容(フォームの値・添付)を複製した新しい下書きを作って開く。
                  const path = resubmissionPath(request)
                  if (path !== null) {
                    void navigate(path)
                    return
                  }
                  resubmitDraft.mutate(requestId, {
                    onSuccess: (draft) => {
                      notify.success('申請し直すための下書きを作成しました')
                      void navigate(`/requests/${draft.id}`)
                    },
                  })
                }}
              >
                申請し直す
              </Button>
              {resubmitErrors.rest != null && <ErrorMessage error={resubmitErrors.rest} />}
            </div>
          )}

          {isApplicant && request.status === 'draft' && (
            <div className="flex flex-col gap-2">
              <Button
                isLoading={submitRequest.isPending}
                onClick={() =>
                  submitRequest.mutate({ id: requestId }, { onSuccess: () => notify.success('申請を提出しました') })
                }
              >
                提出する
              </Button>
              {submitErrors.rest != null && <ErrorMessage error={submitErrors.rest} />}
            </div>
          )}

          {isApplicant && canCancel && ['draft', 'submitted'].includes(request.status) && (
            <ConfirmActionDialog
              triggerLabel="取消"
              triggerVariant="danger"
              title={`「${request.title}」を取り消しますか?`}
              description="この操作は元に戻せません。申請は取消状態になります。"
              confirmLabel="取り消す"
              isPending={cancelRequest.isPending}
              error={cancelErrors.rest}
              onConfirm={handleCancel}
              onOpenChange={(open) => {
                if (open) {
                  setCancelError(null)
                  setCancelReasonError(null)
                }
              }}
            >
              <FormField label="取消理由" htmlFor="cancel-reason" required error={cancelReasonError ?? cancelErrors.of('reason')}>
                <Input id="cancel-reason" placeholder="取消理由" value={reason} onChange={(e) => setReason(e.target.value)} />
              </FormField>
            </ConfirmActionDialog>
          )}

          {isApprover && request.status === 'submitted' && (
            <>
              <Button onClick={() => setApproveOpen(true)}>承認する</Button>
              <ConfirmActionDialog
                open={approveOpen}
                onOpenChange={(open) => {
                  setApproveOpen(open)
                  if (open) approveRequest.reset()
                }}
                title="この申請を承認しますか?"
                description="承認すると取り消せません。申請者に承認の通知が届きます。"
                confirmLabel="承認する"
                confirmVariant="primary"
                isPending={approveRequest.isPending}
                error={approveRequest.error}
                onConfirm={async () => {
                  await approveRequest.mutateAsync(requestId)
                  notify.success('申請を承認しました')
                }}
              />
              <div className="flex flex-col gap-1">
                <div className="flex items-center gap-2">
                  <Input placeholder="差戻しコメント" value={comment} onChange={(e) => setComment(e.target.value)} />
                  <Button
                    variant="secondary"
                    isLoading={returnRequest.isPending}
                    disabled={!comment}
                    onClick={() =>
                      returnRequest.mutate(
                        { id: requestId, comment },
                        { onSuccess: () => notify.success('申請を差し戻しました') },
                      )
                    }
                  >
                    差戻す
                  </Button>
                  {canReject && (
                    <ConfirmActionDialog
                      triggerLabel="却下"
                      triggerVariant="danger"
                      title={`「${request.title}」を却下しますか?`}
                      description="却下すると、この申請は終了します。申請者は、内容を直して、「申請し直す」から新しい申請を出せます。直してほしい場合は、差戻しを使ってください。"
                      confirmLabel="却下する"
                      isPending={rejectRequest.isPending}
                      error={rejectErrors.rest}
                      onConfirm={async () => {
                        if (!rejectReason) {
                          setRejectError(null)
                          setRejectReasonError('却下理由を入力してください。')
                          throw new Error('却下理由を入力してください。')
                        }
                        setRejectError(null)
                        setRejectReasonError(null)
                        try {
                          await rejectRequest.mutateAsync({ id: requestId, reason: rejectReason })
                          setRejectReason('')
                          notify.success('申請を却下しました')
                        } catch (e) {
                          setRejectError(e as Error)
                          throw e
                        }
                      }}
                      onOpenChange={(open) => {
                        if (open) {
                          setRejectError(null)
                          setRejectReasonError(null)
                        }
                      }}
                    >
                      <FormField label="却下理由" htmlFor="reject-reason" required error={rejectReasonError ?? rejectErrors.of('reason')}>
                        <Input
                          id="reject-reason"
                          placeholder="却下理由"
                          value={rejectReason}
                          onChange={(e) => setRejectReason(e.target.value)}
                        />
                      </FormField>
                    </ConfirmActionDialog>
                  )}
                </div>
                {returnErrors.of('comment') && <p className="text-xs text-destructive">{returnErrors.of('comment')}</p>}
                {!comment && <p className="text-xs text-muted-foreground">差戻しコメントを入力してください。</p>}
                {returnErrors.rest != null && <ErrorMessage error={returnErrors.rest} />}
              </div>
            </>
          )}
        </div>
      </div>
    </Card>
    </div>
  )
}
