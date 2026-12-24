import { useEffect, useState } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import { BackLink } from '../../components/BackLink/BackLink'
import { useForwardState, useSearchParamsKeepingBackState } from '../../navigation/backState'
import { Badge } from '../../components/Badge/Badge'
import { Button } from '../../components/Button/Button'
import { Card } from '../../components/Card/Card'
import { ConfirmActionDialog } from '../../components/ConfirmActionDialog/ConfirmActionDialog'
import { RESUBMISSION_OF_PARAM, rejectedOriginOf } from '../../utils/resubmission'
import { useWorkflowRequest } from '../../hooks/useWorkflowRequests'
import { LeaveCancelAction } from '../../components/LeaveCancelAction/LeaveCancelAction'
import { LeaveCancelFromResubmission } from '../../components/LeaveCancelFromResubmission/LeaveCancelFromResubmission'
import { ResubmissionBanner } from '../../components/ResubmissionBanner/ResubmissionBanner'
import { LeaveReturnedNotice } from '../../components/LeaveReturnedNotice/LeaveReturnedNotice'
import { DatePicker } from '../../components/DatePicker/DatePicker'
import { LeaveTargetDates } from '../../components/LeaveTargetDates/LeaveTargetDates'
import { DateRangePicker, type DateRangeValue } from '../../components/DateRangePicker/DateRangePicker'
import { EmptyState } from '../../components/EmptyState/EmptyState'
import { fieldErrors } from '../../utils/fieldErrors'
import { ErrorMessage } from '../../components/ErrorMessage/ErrorMessage'
import { FormField } from '../../components/FormField/FormField'
import { LoadingState } from '../../components/LoadingState/LoadingState'
import { Pagination } from '../../components/Pagination/Pagination'
import { Input } from '../../components/ui/input'
import { NativeSelect } from '../../components/ui/native-select'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '../../components/ui/table'
import { ApproverPicker } from '../../components/ApproverPicker/ApproverPicker'
import type { PaidLeaveType } from '../../api/types'
import { useAppSettings } from '../../contexts/useAppSettings'
import {
  useCancelPaidLeaveRequest,
  useCreatePaidLeaveRequest,
  useMyPaidLeaveGrants,
  useMyPaidLeaveRequests,
} from '../../hooks/usePaidLeave'
import { useLeaveNonWorkingDates } from '../../hooks/useLeaveNonWorkingDates'
import { notify } from '../../lib/notify'
import { isValidPageParam } from '../../utils/searchParamValidators'
import { paidLeaveRequestStatusLabel, paidLeaveTypeLabel } from '../../utils/statusLabels'
import {
  LEAVE_REQUEST_MAX_DATES,
  enumerateDates,
  exceedsLeaveDateLimit,
  formatLeavePeriod,
  leaveDatesOf,
} from '../../utils/leaveDates'

const LEAVE_TYPE_OPTIONS: Array<{ value: PaidLeaveType; label: string }> = [
  { value: 'full', label: '全休' },
  { value: 'am_half', label: '午前半休' },
  { value: 'pm_half', label: '午後半休' },
  { value: 'hourly', label: '時間休' },
]

type TargetDateMode = 'dates' | 'range'

const ISO_DATE_PATTERN = /^\d{4}-\d{2}-\d{2}$/

const PAID_LEAVE_TYPE_VALUES: readonly PaidLeaveType[] = ['full', 'am_half', 'pm_half', 'hourly']

/** 「申請し直す」から来たとき、元の取得単位を初期値にする(不正な値は全休)。 */
function initialLeaveType(value: string | null): PaidLeaveType {
  return PAID_LEAVE_TYPE_VALUES.find((v) => v === value) ?? 'full'
}

/** 期間指定(from〜to)を暦日1日ずつの"YYYY-MM-DD"配列に列挙する(両端含む)。 */
function enumerateRange(range: DateRangeValue | undefined): string[] {
  if (!range?.from) return []
  return enumerateDates(range.from, range.to ?? range.from)
}

function PaidLeaveRequestForm() {
  const { systemSettings } = useAppSettings()
  const approvalRequired = systemSettings.paid_leave_requires_approval

  const [searchParams] = useSearchParams()
  const dateParam = searchParams.get('date')
  const initialDate = dateParam && ISO_DATE_PATTERN.test(dateParam) ? dateParam : undefined
  const datesParam = searchParams.get('dates')
  const initialDates = datesParam
    ? Array.from(
        new Set(
          [...datesParam.split(','), ...(initialDate ? [initialDate] : [])].filter((d) => ISO_DATE_PATTERN.test(d)),
        ),
      ).sort()
    : initialDate
      ? [initialDate]
      : []

  const [targetMode, setTargetMode] = useState<TargetDateMode>('dates')
  const [selectedDates, setSelectedDates] = useState<string[]>(() => initialDates)
  const [range, setRange] = useState<DateRangeValue | undefined>(undefined)
  const [leaveType, setLeaveType] = useState<PaidLeaveType>(() => initialLeaveType(searchParams.get('leaveType')))
  const [hours, setHours] = useState(() => searchParams.get('hours') ?? '')
  const [approverUserId, setApproverUserId] = useState<string | undefined>(() => searchParams.get('approver') ?? undefined)
  const [reason, setReason] = useState(() => searchParams.get('reason') ?? '')
  // 元の申請が却下されたときは、その前回の却下理由を出す(差戻しの表示は変えない)。
  const resubmissionOrigin = useWorkflowRequest(searchParams.get(RESUBMISSION_OF_PARAM) ?? '')
  // 差し戻された申請の「申請し直す」から来たときの元のワークフローID(新しい申請に元への参照として渡す)。
  const [resubmissionOf, setResubmissionOf] = useState<string | undefined>(
    () => searchParams.get(RESUBMISSION_OF_PARAM) ?? undefined,
  )

  const createRequest = useCreatePaidLeaveRequest(approvalRequired)

  const targetDates = targetMode === 'range' ? enumerateRange(range) : selectedDates
  const nonWorkingDates = useLeaveNonWorkingDates(targetDates)
  const isMultiDay = targetDates.length > 1
  const effectiveLeaveType: PaidLeaveType = isMultiDay ? 'full' : leaveType

  // 描く項目と同じ条件で、項目の下に出す422のキーを組み立てる(複数日は取得単位・時間の入力を描かない)。
  const { of, ofAny, rest } = fieldErrors(createRequest.error, [
    'dates',
    'dates.*',
    'target_date',
    'reason',
    ...(!isMultiDay ? (['leave_type'] as const) : []),
    ...(!isMultiDay && leaveType === 'hourly' ? (['hours'] as const) : []),
    ...(approvalRequired ? (['approver_user_id'] as const) : []),
  ] as const)

  const datesError = ofAny('dates')[0] ?? of('target_date')

  const canSubmit =
    targetDates.length > 0 &&
    nonWorkingDates.length === 0 &&
    !exceedsLeaveDateLimit(targetDates, nonWorkingDates) &&
    (!approvalRequired || approverUserId) &&
    (isMultiDay || effectiveLeaveType !== 'hourly' || Number(hours) > 0)

  const disabledReason =
    targetDates.length === 0
      ? '対象日を1つ以上選択してください。'
      : nonWorkingDates.length > 0
        ? '勤務予定日ではない日を外してください。'
        : exceedsLeaveDateLimit(targetDates, nonWorkingDates)
          ? `一度に申請できるのは${LEAVE_REQUEST_MAX_DATES}日までです。日付を減らしてください。`
          : approvalRequired && !approverUserId
          ? '承認者を選択してください。'
          : !isMultiDay && effectiveLeaveType === 'hourly' && !(Number(hours) > 0)
            ? '取得時間を入力してください。'
            : null

  /** 日付を選ぶと即座に対象日一覧へ加える(重複は無視し、日付順に並べる)。 */
  const addDate = (value: string | undefined) => {
    if (!value) return
    setSelectedDates((prev) => (prev.includes(value) ? prev : [...prev, value].sort()))
  }

  const removeDate = (value: string) => setSelectedDates((prev) => prev.filter((d) => d !== value))

  const resetForm = () => {
    setTargetMode('dates')
    setSelectedDates([])
    setRange(undefined)
    setHours('')
    setApproverUserId(undefined)
    setReason('')
    setResubmissionOf(undefined)
  }

  const handleSubmit = async () => {
    if (approvalRequired && !approverUserId) return
    if (targetDates.length === 0) return
    if (nonWorkingDates.length > 0) return
    if (exceedsLeaveDateLimit(targetDates, nonWorkingDates)) return

    // 選んだ日は1回の送信(dates)で1つの申請にする。どれか1日でも拒否されると全体が拒否される(何も申請されない)。
    try {
      await createRequest.mutateAsync({
        dates: targetDates,
        leave_type: effectiveLeaveType,
        hours: effectiveLeaveType === 'hourly' ? Number(hours) : undefined,
        approver_user_id: approverUserId || undefined,
        reason: reason || undefined,
        resubmission_of: resubmissionOf,
      })
    } catch {
      return
    }

    notify.success(`${targetDates.length}日分の有給申請を送信しました`)
    resetForm()
  }

  return (
    <div className="flex flex-col gap-4">
      {resubmissionOf && (
        <ResubmissionBanner originId={resubmissionOf} rejected={rejectedOriginOf(resubmissionOrigin.data)} />
      )}
      {rest != null && <ErrorMessage error={rest} />}

      <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
        <FormField label="対象日の指定方法" htmlFor="paid-leave-target-mode">
          <NativeSelect
            id="paid-leave-target-mode"
            value={targetMode}
            onChange={(e) => setTargetMode(e.target.value as TargetDateMode)}
          >
            <option value="dates">日付を指定</option>
            <option value="range">期間を指定</option>
          </NativeSelect>
        </FormField>

        {targetMode === 'dates' ? (
          <FormField label="対象日" htmlFor="paid-leave-target-date" required error={datesError}>
            <div className="flex flex-col gap-2">
              <DatePicker id="paid-leave-target-date" value={undefined} onChange={addDate} />
              <LeaveTargetDates dates={selectedDates} nonWorkingDates={nonWorkingDates} onRemove={removeDate} />
            </div>
          </FormField>
        ) : (
          <FormField label="対象日(期間)" htmlFor="paid-leave-target-range" required error={datesError}>
            <div className="flex flex-col gap-2">
              <DateRangePicker id="paid-leave-target-range" value={range} onChange={setRange} />
              <LeaveTargetDates dates={targetDates} nonWorkingDates={nonWorkingDates} />
            </div>
          </FormField>
        )}

        {isMultiDay ? (
          <p className="text-xs text-muted-foreground sm:col-span-2">
            複数日をまとめて申請する場合、取得単位は全休固定になります。
          </p>
        ) : (
          <FormField label="取得単位" htmlFor="paid-leave-type" required error={of('leave_type')}>
            <NativeSelect
              id="paid-leave-type"
              value={leaveType}
              onChange={(e) => setLeaveType(e.target.value as PaidLeaveType)}
            >
              {LEAVE_TYPE_OPTIONS.map((option) => (
                <option key={option.value} value={option.value}>
                  {option.label}
                </option>
              ))}
            </NativeSelect>
          </FormField>
        )}

        {!isMultiDay && leaveType === 'hourly' && (
          <FormField label="取得時間" htmlFor="paid-leave-hours" required error={of('hours')}>
            <Input
              id="paid-leave-hours"
              type="number"
              min="0.5"
              step="0.5"
              value={hours}
              onChange={(e) => setHours(e.target.value)}
            />
          </FormField>
        )}

        {approvalRequired ? (
          <FormField label="承認者" htmlFor="paid-leave-approver" required error={of('approver_user_id')}>
            <ApproverPicker id="paid-leave-approver" value={approverUserId} onChange={setApproverUserId} />
          </FormField>
        ) : (
          <p className="text-xs text-muted-foreground sm:col-span-2">
            現在の設定では有給申請に承認は不要です。申請すると同時に確定します。
          </p>
        )}

        <FormField label="理由(任意)" htmlFor="paid-leave-reason" error={of('reason')}>
          <Input id="paid-leave-reason" value={reason} onChange={(e) => setReason(e.target.value)} />
        </FormField>
      </div>

      <div className="flex flex-col items-start gap-1">
        <Button isLoading={createRequest.isPending} disabled={!canSubmit} onClick={handleSubmit}>
          申請する
        </Button>
        {!canSubmit && disabledReason && <p className="text-xs text-muted-foreground">{disabledReason}</p>}
      </div>
    </div>
  )
}

function MyPaidLeaveRequestList() {
  const { systemSettings } = useAppSettings()
  const approvalRequired = systemSettings.paid_leave_requires_approval
  const [searchParams, setSearchParams] = useSearchParamsKeepingBackState()
  const requestPageParam = searchParams.get('requestPage')
  const requestPage = isValidPageParam(requestPageParam) ? Number(requestPageParam) : 1
  const { data, isLoading, error } = useMyPaidLeaveRequests({ page: requestPage })
  const cancelRequest = useCancelPaidLeaveRequest()

  useEffect(() => {
    if (requestPageParam === null || isValidPageParam(requestPageParam)) return
    setSearchParams(
      (prev) => {
        const next = new URLSearchParams(prev)
        next.delete('requestPage')
        return next
      },
      { replace: true },
    )
  }, [requestPageParam, setSearchParams])

  if (isLoading) return <LoadingState />
  if (error) return <ErrorMessage error={error} fallback="有給申請の取得に失敗しました。" />

  const requests = data?.data ?? []

  if (data?.meta.total === 0) {
    return <EmptyState title="有給申請はまだありません。" description="有給を申請すると、ここに一覧が表示されます。" />
  }

  function handlePageChange(nextPage: number) {
    setSearchParams(
      (prev) => {
        const next = new URLSearchParams(prev)
        if (nextPage <= 1) next.delete('requestPage')
        else next.set('requestPage', String(nextPage))
        return next
      },
      { replace: true },
    )
  }

  return (
    <>
      <ul className="divide-y divide-border">
        {requests.map((req) => {
          const { label, tone } = paidLeaveRequestStatusLabel(req.status, req.is_rejection)
          return (
            <li key={req.id} className="flex items-center justify-between gap-3 py-3">
              <div className="flex items-center gap-4 text-sm">
                <span className="text-foreground">{formatLeavePeriod(leaveDatesOf(req))}</span>
                <span className="text-muted-foreground">{paidLeaveTypeLabel(req.leave_type)}</span>
                <span className="text-muted-foreground">{req.requested_days}日</span>
                <Badge tone={tone}>{label}</Badge>
              </div>
              <div className="flex flex-col items-end gap-2">
                {req.status === 'returned' && (
                  <LeaveReturnedNotice workflowRequestId={req.workflow_request_id} isRejection={req.is_rejection} />
                )}
                {/* 取消は元に戻せない操作(SKILL.md §2.12)のため、ConfirmActionDialogで結果を確認させる
                    (WorkflowRequestDetailPageの取消確認と同じ扱い)。差戻しは終わりの結果なので取消できない。 */}
                {req.status === 'submitted' && (
                  <ConfirmActionDialog
                    triggerLabel="取消"
                    triggerVariant="secondary"
                    title={`${formatLeavePeriod(leaveDatesOf(req))}の有給申請を取り消しますか?`}
                    description="この操作は元に戻せません。申請は取消状態になります。"
                    confirmLabel="取消する"
                    isPending={cancelRequest.isPending && cancelRequest.variables === req.id}
                    error={cancelRequest.variables === req.id ? cancelRequest.error : undefined}
                    onConfirm={async () => {
                      await cancelRequest.mutateAsync(req.id)
                      notify.success(`${formatLeavePeriod(leaveDatesOf(req))}の有給申請を取り消しました`)
                    }}
                  />
                )}
                {/* 承認済みの休暇の取消は、その休暇の種類の承認の設定に従う(承認不要: 直接取り消す、承認が必要: 取消を申請する)。 */}
                {req.status === 'approved' && (
                  <LeaveCancelAction
                    kind="paid"
                    requestId={req.id}
                    periodLabel={formatLeavePeriod(leaveDatesOf(req))}
                    leaveName={'有給休暇'}
                    approvalRequired={approvalRequired}
                    cancellation={req.cancellation}
                  />
                )}
              </div>
            </li>
          )
        })}
      </ul>
      {data && (
        <Pagination
          currentPage={data.meta.current_page}
          lastPage={data.meta.last_page}
          total={data.meta.total}
          onPageChange={handlePageChange}
        />
      )}
    </>
  )
}

/**
 * UC-P001: 自分の有給付与状況を確認する。
 * UC-P003: 有給を申請する。
 */
export function MyPaidLeavePage() {
  const { systemSettings } = useAppSettings()
  const forwardState = useForwardState()
  const { data, isLoading, error } = useMyPaidLeaveGrants()

  if (isLoading) return <LoadingState />
  if (error) return <ErrorMessage error={error} fallback="有給情報の取得に失敗しました。" />

  const grants = data ?? []
  const totalRemaining = grants.reduce((sum, grant) => sum + grant.remaining_days, 0)

  return (
    <div className="flex flex-col gap-6">
      <BackLink />
      <LeaveCancelFromResubmission
        kind="paid"
        leaveName={'有給休暇'}
        approvalRequired={systemSettings.paid_leave_requires_approval}
      />
      <Card
        title="有給"
        actions={
          <Button asChild variant="secondary">
            <Link to="/paid-leave/history" state={forwardState}>履歴を見る</Link>
          </Button>
        }
      >
        <p className="mb-4 text-sm text-foreground">
          残り<strong className="mx-1 text-lg font-semibold">{totalRemaining}</strong>日
        </p>

        {grants.length === 0 ? (
          <EmptyState title="有給の付与はまだありません。" description="有給が付与されると、ここに一覧が表示されます。" />
        ) : (
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>付与日</TableHead>
                <TableHead>失効日</TableHead>
                <TableHead>付与日数</TableHead>
                <TableHead>使用日数</TableHead>
                <TableHead>残日数</TableHead>
                <TableHead className="whitespace-normal min-w-48">付与理由</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              {grants.map((grant) => (
                <TableRow key={grant.id}>
                  <TableCell>{grant.granted_on}</TableCell>
                  <TableCell>{grant.expires_on}</TableCell>
                  <TableCell>{grant.granted_days}</TableCell>
                  <TableCell>{grant.used_days}</TableCell>
                  <TableCell>{grant.remaining_days}</TableCell>
                  <TableCell className="whitespace-normal min-w-48 text-muted-foreground">
                    {grant.source === 'carried_over' ? '繰越(システム外からの持ち込み)' : (grant.grant_reason ?? '-')}
                  </TableCell>
                </TableRow>
              ))}
            </TableBody>
          </Table>
        )}
      </Card>

      <Card title="有給を申請する">
        <PaidLeaveRequestForm />
      </Card>

      <Card title="有給申請">
        <MyPaidLeaveRequestList />
      </Card>
    </div>
  )
}
