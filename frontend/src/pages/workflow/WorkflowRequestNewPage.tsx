import { useMemo, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import type { Attachment, RequestType, WorkflowRequest, WorkflowRequestHistoryEntry } from '../../api/types'
import { useAuth } from '../../auth/useAuth'
import { ResubmissionBanner } from '../../components/ResubmissionBanner/ResubmissionBanner'
import { RESUBMISSION_OF_PARAM } from '../../utils/resubmission'
import { useAttachments } from '../../hooks/useAttachments'
import { BackLink } from '../../components/BackLink/BackLink'
import { Button } from '../../components/Button/Button'
import { Card } from '../../components/Card/Card'
import { DatePicker } from '../../components/DatePicker/DatePicker'
import { ErrorMessage } from '../../components/ErrorMessage/ErrorMessage'
import { FormActions } from '../../components/FormActions/FormActions'
import { FormField } from '../../components/FormField/FormField'
import { FormLayout } from '../../components/FormLayout/FormLayout'
import { LoadingState } from '../../components/LoadingState/LoadingState'
import { Input } from '../../components/ui/input'
import { NativeSelect } from '../../components/ui/native-select'
import { ApproverPicker } from '../../components/ApproverPicker/ApproverPicker'
import { useBackTarget, useKeepBackState, useSearchParamsKeepingBackState } from '../../navigation/backState'
import { notify } from '../../lib/notify'
import { fieldErrors } from '../../utils/fieldErrors'
import { useRequestTypes } from '../../hooks/useRequestTypes'
import { useUnsavedChangesGuard } from '../../hooks/useUnsavedChangesGuard'
import { isWorkflowRequestNewDirty } from './workflowRequestNewDirty'
import {
  useCreateWorkflowRequest,
  useSubmitWorkflowRequest,
  useWorkflowRequest,
  useWorkflowRequestHistory,
} from '../../hooks/useWorkflowRequests'

type RequestNewInitial = {
  requestTypeCode: string
  title: string
  formValues: Record<string, string>
  approverUserId?: string
}

/** 「申請し直す」の元の申請から取り込んだ内容(元は差戻し・却下された本人の申請だけ。元の状態に応じて前回の理由を1つ持つ)。 */
type Resubmission = {
  originId: string
  returned?: { comment: string | null; returnedByName: string | null; returnedAt: string | null }
  rejected?: { reason: string | null; rejectedByName: string | null; rejectedAt: string | null }
  attachments: Attachment[]
}

/**
 * URLクエリから初期値を作る。`type`が有効な申請種別に無ければ無視し、
 * form項目はその種別のform_schemaに存在するkeyのみ取り込む。
 */
function buildInitial(searchParams: URLSearchParams, requestTypes: RequestType[]): RequestNewInitial {
  const selected = requestTypes.find((type) => type.code === searchParams.get('type'))
  const formValues: Record<string, string> = {}
  if (selected) {
    for (const field of selected.form_schema) {
      const value = searchParams.get(field.key)
      if (value !== null) formValues[field.key] = value
    }
  }
  return {
    requestTypeCode: selected?.code ?? '',
    title: searchParams.get('title') ?? '',
    formValues,
  }
}

/**
 * UC-W002: 社員が申請する(下書き保存または申請)。
 * URLクエリ(`type`・`title`・form_schemaの各key)で初期値を受け取れる。
 */
export function WorkflowRequestNewPage() {
  const [searchParams] = useSearchParamsKeepingBackState()
  const { data: requestTypes, isLoading: isLoadingTypes, error: typesError } = useRequestTypes()

  if (isLoadingTypes) return <LoadingState />
  if (typesError) return <ErrorMessage error={typesError} fallback="申請種別の取得に失敗しました。" />

  const types = requestTypes ?? []
  const originId = searchParams.get(RESUBMISSION_OF_PARAM)
  if (originId) return <ResubmissionLoader originId={originId} requestTypes={types} searchParams={searchParams} />
  return <WorkflowRequestNewForm requestTypes={types} initial={buildInitial(searchParams, types)} />
}

/** 元の申請の差戻しの理由(履歴の最後の差戻し)。 */
function lastReturned(history: WorkflowRequestHistoryEntry[] | undefined, original: WorkflowRequest): NonNullable<Resubmission['returned']> {
  const entry = [...(history ?? [])].reverse().find((item) => item.action === 'returned')
  return {
    comment: entry?.comment ?? null,
    returnedByName: original.approver?.name ?? null,
    returnedAt: entry?.occurred_at ?? original.returned_at,
  }
}

/** 元の申請の却下の理由(却下した人は承認者。却下できるのは承認者だけ)。 */
function lastRejected(original: WorkflowRequest): NonNullable<Resubmission['rejected']> {
  return {
    reason: original.rejection_reason ?? null,
    rejectedByName: original.approver?.name ?? null,
    rejectedAt: original.rejected_at ?? null,
  }
}

/**
 * `resubmissionOf`クエリの元の申請(差戻し・却下・本人)を取得し、内容・承認者・添付名・前回の理由を取り込む。
 * 元が差戻し・却下でない・本人でない・取得できない場合は取り込まず、通常の新規申請画面を開く
 * (このとき`resubmission_of`も送らない)。
 */
function ResubmissionLoader({
  originId,
  requestTypes,
  searchParams,
}: {
  originId: string
  requestTypes: RequestType[]
  searchParams: URLSearchParams
}) {
  const { user } = useAuth()
  const original = useWorkflowRequest(originId)
  const data = original.data
  const type = requestTypes.find((item) => item.code === data?.request_type?.code)
  const usable =
    data !== undefined &&
    (data.status === 'returned' || data.status === 'rejected') &&
    data.applicant?.id === user?.id &&
    type !== undefined
  const history = useWorkflowRequestHistory(usable ? originId : '')
  const attachments = useAttachments('workflow_request', usable ? originId : '')

  if (original.isLoading || (usable && (history.isLoading || attachments.isLoading))) return <LoadingState />
  if (!usable || !data || !type) {
    return <WorkflowRequestNewForm requestTypes={requestTypes} initial={buildInitial(searchParams, requestTypes)} />
  }

  const formValues: Record<string, string> = {}
  for (const field of type.form_schema) {
    const value = data.form_data[field.key]
    if (typeof value === 'string' || typeof value === 'number' || typeof value === 'boolean') {
      formValues[field.key] = String(value)
    }
  }

  return (
    <WorkflowRequestNewForm
      requestTypes={requestTypes}
      initial={{
        requestTypeCode: type.code,
        title: searchParams.get('title') ?? data.title,
        formValues,
        approverUserId: data.approver?.id,
      }}
      resubmission={{
        originId,
        ...(data.status === 'rejected'
          ? { rejected: lastRejected(data) }
          : { returned: lastReturned(history.data, data) }),
        attachments: attachments.data ?? [],
      }}
    />
  )
}

function WorkflowRequestNewForm({
  requestTypes,
  initial,
  resubmission,
}: {
  requestTypes: RequestType[]
  initial: RequestNewInitial
  resubmission?: Resubmission
}) {
  const navigate = useNavigate()
  const keepState = useKeepBackState()
  const backTarget = useBackTarget()

  const [requestTypeCode, setRequestTypeCode] = useState(() => initial.requestTypeCode)
  const [title, setTitle] = useState(() => initial.title)
  const [formValues, setFormValues] = useState<Record<string, string>>(() => initial.formValues)
  const [approverUserId, setApproverUserId] = useState<string | undefined>(() => initial.approverUserId)

  // 比べる元は最初の描画の初期値(URLクエリの初期値を含む)。
  const [base] = useState<RequestNewInitial & { approverUserId: string | undefined }>(() => ({
    ...initial,
    approverUserId: initial.approverUserId,
  }))
  const { navigateAfterSave } = useUnsavedChangesGuard(
    isWorkflowRequestNewDirty(base, { requestTypeCode, title, formValues, approverUserId }),
  )

  const createRequest = useCreateWorkflowRequest()
  const submitRequest = useSubmitWorkflowRequest()

  const selectedType = useMemo(
    () => requestTypes.find((type) => type.code === requestTypeCode),
    [requestTypes, requestTypeCode],
  )

  const isBusy = createRequest.isPending || submitRequest.isPending
  const { of, rest } = fieldErrors(createRequest.error ?? submitRequest.error, [
    'request_type_code',
    'title',
    'approver_user_id',
  ])

  const handleSave = async (submitAfterCreate: boolean) => {
    const created = await createRequest.mutateAsync({
      request_type_code: requestTypeCode,
      title,
      form_data: formValues,
      approver_user_id: approverUserId,
      resubmission_of: resubmission?.originId,
    })

    if (submitAfterCreate) {
      await submitRequest.mutateAsync({ id: created.id, approverUserId })
      notify.success('申請を提出しました')
    } else {
      notify.success('申請を下書き保存しました')
    }

    navigateAfterSave(`/requests/${created.id}`, { state: keepState })
  }

  return (
    <div className="flex flex-col gap-6">
      <BackLink />

      {resubmission && (
        <ResubmissionBanner originId={resubmission.originId} returned={resubmission.returned} rejected={resubmission.rejected} />
      )}

      <Card title="新規申請">
        <FormLayout>
          <FormField label="申請種別" htmlFor="request-type" required error={of('request_type_code')}>
            <NativeSelect
              id="request-type"
              value={requestTypeCode}
              disabled={resubmission !== undefined}
              onChange={(e) => {
                setRequestTypeCode(e.target.value)
                setFormValues({})
              }}
            >
              <option value="">選択してください</option>
              {requestTypes.map((type) => (
                <option key={type.code} value={type.code}>
                  {type.name}
                </option>
              ))}
            </NativeSelect>
          </FormField>

          <FormField label="タイトル" htmlFor="title" required error={of('title')}>
            <Input id="title" value={title} onChange={(e) => setTitle(e.target.value)} />
          </FormField>

          {selectedType?.form_schema.map((field) => (
            <FormField key={field.key} label={field.label} htmlFor={`field-${field.key}`} required={field.required}>
              {field.type === 'date' ? (
                <DatePicker
                  id={`field-${field.key}`}
                  value={formValues[field.key] || undefined}
                  onChange={(date) => setFormValues((prev) => ({ ...prev, [field.key]: date ?? '' }))}
                />
              ) : (
                <Input
                  id={`field-${field.key}`}
                  type={field.type === 'number' ? 'number' : 'text'}
                  value={formValues[field.key] ?? ''}
                  onChange={(e) => setFormValues((prev) => ({ ...prev, [field.key]: e.target.value }))}
                />
              )}
            </FormField>
          ))}

          {resubmission && resubmission.attachments.length > 0 && (
            <FormField label="添付ファイル" htmlFor="resubmission-attachments">
              <div id="resubmission-attachments" className="flex flex-col gap-1 text-sm text-foreground">
                <p>元の申請の添付{resubmission.attachments.length}件を引き継ぎます</p>
                <ul className="list-disc pl-5 text-muted-foreground">
                  {resubmission.attachments.map((attachment) => (
                    <li key={attachment.id}>{attachment.file_name}</li>
                  ))}
                </ul>
              </div>
            </FormField>
          )}

          <FormField label="承認者" htmlFor="approver" required error={of('approver_user_id')}>
            <ApproverPicker id="approver" value={approverUserId} onChange={setApproverUserId} />
          </FormField>

          {(!requestTypeCode || !title) && (
            <p className="mb-2 text-xs text-muted-foreground">申請種別とタイトルを入力すると保存できます。</p>
          )}
          {requestTypeCode && title && !approverUserId && (
            <p className="mb-2 text-xs text-muted-foreground">提出するには承認者を選択してください。</p>
          )}
          {rest != null && <ErrorMessage error={rest} />}
          <FormActions>
            <Button variant="secondary" disabled={isBusy} onClick={() =>
                backTarget ? navigate(backTarget.to, { state: backTarget.state, replace: true }) : navigate('/requests')
              }>
              キャンセル
            </Button>
            <Button
              variant="secondary"
              isLoading={isBusy}
              disabled={!requestTypeCode || !title}
              onClick={() => void handleSave(false).catch(() => undefined)}
            >
              下書き保存
            </Button>
            <Button
              isLoading={isBusy}
              disabled={!requestTypeCode || !title || !approverUserId}
              onClick={() => void handleSave(true).catch(() => undefined)}
            >
              提出する
            </Button>
          </FormActions>
        </FormLayout>
      </Card>
    </div>
  )
}
