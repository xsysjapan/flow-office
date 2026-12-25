import { useEffect, useState } from 'react'
import { useSearchParams } from 'react-router-dom'
import { BackLink } from '../../components/BackLink/BackLink'
import { useSearchParamsKeepingBackState } from '../../navigation/backState'
import { Alert, AlertDescription } from '../../components/ui/alert'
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
import type { CompensatoryLeaveBalance, CompensatoryLeaveRequestResponse, PaidLeaveType } from '../../api/types'
import { useAppSettings } from '../../contexts/useAppSettings'
import {
  useCancelCompensatoryLeaveRequest,
  useCreateCompensatoryLeaveRequest,
  useMyCompensatoryLeaveBalance,
  useMyCompensatoryLeaveGrants,
  useMyCompensatoryLeaveRequests,
} from '../../hooks/useCompensatoryLeave'
import { isValidPageParam } from '../../utils/searchParamValidators'
import { useLeaveNonWorkingDates } from '../../hooks/useLeaveNonWorkingDates'
import { notify } from '../../lib/notify'
import { paidLeaveRequestStatusLabel, paidLeaveTypeLabel } from '../../utils/statusLabels'
import { formatCompensatoryAmount, formatMinutesAsDuration } from '../../utils/compensatoryLeaveAmount'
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

function formatMinutes(minutes: number | null): string {
  return minutes === null ? '-' : String(minutes)
}

/** 注意の表示(警告バナー・申請後の警告)。既存の警告の箱(承認差戻しの注記)と同じ配色。 */
const WARNING_ALERT_CLASS = 'border-warning/40 bg-warning/10 text-foreground'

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

function CompensatoryLeaveRequestForm() {
  const { systemSettings } = useAppSettings()
  const approvalRequired = systemSettings.compensatory_leave_requires_approval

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

  const createRequest = useCreateCompensatoryLeaveRequest(approvalRequired)
  // 送信成功後の応答のwarnings(申請は成功扱い。次の送信まで表示する)。
  const [submitWarnings, setSubmitWarnings] = useState<string[]>([])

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
    setSubmitWarnings([])
    let response: CompensatoryLeaveRequestResponse
    try {
      response = await createRequest.mutateAsync({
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

    notify.success(`${targetDates.length}日分の代休申請を送信しました`)
    setSubmitWarnings(response.warnings)
    resetForm()
  }

  return (
    <div className="flex flex-col gap-4">
      {resubmissionOf && (
        <ResubmissionBanner originId={resubmissionOf} rejected={rejectedOriginOf(resubmissionOrigin.data)} />
      )}
      {rest != null && <ErrorMessage error={rest} />}
      {submitWarnings.length > 0 && (
        <Alert className={WARNING_ALERT_CLASS}>
          <AlertDescription>
            {submitWarnings.map((warning) => (
              <p key={warning}>{warning}</p>
            ))}
          </AlertDescription>
        </Alert>
      )}

      <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
        <FormField label="対象日の指定方法" htmlFor="compensatory-leave-target-mode">
          <NativeSelect
            id="compensatory-leave-target-mode"
            value={targetMode}
            onChange={(e) => setTargetMode(e.target.value as TargetDateMode)}
          >
            <option value="dates">日付を指定</option>
            <option value="range">期間を指定</option>
          </NativeSelect>
        </FormField>

        {targetMode === 'dates' ? (
          <FormField label="対象日" htmlFor="compensatory-leave-target-date" required error={datesError}>
            <div className="flex flex-col gap-2">
              <DatePicker id="compensatory-leave-target-date" value={undefined} onChange={addDate} />
              <LeaveTargetDates dates={selectedDates} nonWorkingDates={nonWorkingDates} onRemove={removeDate} />
            </div>
          </FormField>
        ) : (
          <FormField label="対象日(期間)" htmlFor="compensatory-leave-target-range" required error={datesError}>
            <div className="flex flex-col gap-2">
              <DateRangePicker id="compensatory-leave-target-range" value={range} onChange={setRange} />
              <LeaveTargetDates dates={targetDates} nonWorkingDates={nonWorkingDates} />
            </div>
          </FormField>
        )}

        {isMultiDay ? (
          <p className="text-xs text-muted-foreground sm:col-span-2">
            複数日をまとめて申請する場合、取得単位は全休固定になります。
          </p>
        ) : (
          <FormField label="取得単位" htmlFor="compensatory-leave-type" required error={of('leave_type')}>
            <NativeSelect
              id="compensatory-leave-type"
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
          <FormField label="取得時間" htmlFor="compensatory-leave-hours" required error={of('hours')}>
            <Input
              id="compensatory-leave-hours"
              type="number"
              min="0.5"
              step="0.5"
              value={hours}
              onChange={(e) => setHours(e.target.value)}
            />
          </FormField>
        )}

        {approvalRequired ? (
          <FormField label="承認者" htmlFor="compensatory-leave-approver" required error={of('approver_user_id')}>
            <ApproverPicker id="compensatory-leave-approver" value={approverUserId} onChange={setApproverUserId} />
          </FormField>
        ) : (
          <p className="text-xs text-muted-foreground sm:col-span-2">
            現在の設定では代休申請に承認は不要です。申請すると同時に確定します。
          </p>
        )}

        <FormField label="理由(任意)" htmlFor="compensatory-leave-reason" error={of('reason')}>
          <Input id="compensatory-leave-reason" value={reason} onChange={(e) => setReason(e.target.value)} />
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

/** 残数の表示。数値はバックエンドの残数(未充当の控除後)をそのまま使い、画面では計算しない。 */
function CompensatoryLeaveBalanceSummary({ balance }: { balance: CompensatoryLeaveBalance }) {
  const hasProvisional = balance.provisional_remaining_days > 0 || balance.provisional_remaining_minutes > 0
  const hasUnallocated = balance.unallocated_days > 0 || balance.unallocated_minutes > 0

  return (
    <div className="mb-4 flex flex-col gap-3">
      <p className="text-sm text-foreground">
        残り<strong className="mx-1 text-lg font-semibold">{balance.total_remaining_days}</strong>日
        {balance.total_remaining_minutes > 0 && (
          <span>
            ・<strong className="mx-1 text-lg font-semibold">{formatMinutesAsDuration(balance.total_remaining_minutes)}</strong>
          </span>
        )}
        {hasProvisional && (
          <span className="ml-2 text-sm text-muted-foreground">
            {`(うち仮付与 ${formatCompensatoryAmount(balance.provisional_remaining_days, balance.provisional_remaining_minutes)})`}
          </span>
        )}
      </p>
      {hasUnallocated && (
        <Alert className={WARNING_ALERT_CLASS}>
          <AlertDescription>
            {`付与の確定を待っている代休が ${formatCompensatoryAmount(balance.unallocated_days, balance.unallocated_minutes)}あります。休日出勤した月の月次勤怠を提出すると充当されます。`}
          </AlertDescription>
        </Alert>
      )}
    </div>
  )
}

function MyCompensatoryLeaveRequestList() {
  const { systemSettings } = useAppSettings()
  const approvalRequired = systemSettings.compensatory_leave_requires_approval
  const [searchParams, setSearchParams] = useSearchParamsKeepingBackState()
  const requestPageParam = searchParams.get('requestPage')
  const requestPage = isValidPageParam(requestPageParam) ? Number(requestPageParam) : 1
  const { data, isLoading, error } = useMyCompensatoryLeaveRequests({ page: requestPage })
  const cancelRequest = useCancelCompensatoryLeaveRequest()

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
  if (error) return <ErrorMessage error={error} fallback="代休申請の取得に失敗しました。" />

  const requests = data?.data ?? []

  if (data?.meta.total === 0) {
    return <EmptyState title="代休申請はまだありません。" description="代休を申請すると、ここに一覧が表示されます。" />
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
            <li key={req.id} className="flex flex-wrap items-center justify-between gap-3 py-3">
              {/* 狭い幅(390)では行全体を縦に回し、日付・種別・量は単語の途中で折り返さない(whitespace-nowrap)。 */}
              <div className="flex min-w-0 flex-wrap items-center gap-x-4 gap-y-1 text-sm">
                <span className="whitespace-nowrap text-foreground">{formatLeavePeriod(leaveDatesOf(req))}</span>
                <span className="whitespace-nowrap text-muted-foreground">{paidLeaveTypeLabel(req.leave_type)}</span>
                <span className="whitespace-nowrap text-muted-foreground">{req.requested_days}日</span>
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
                    title={`${formatLeavePeriod(leaveDatesOf(req))}の代休申請を取り消しますか?`}
                    description="この操作は元に戻せません。申請は取消状態になります。"
                    confirmLabel="取消する"
                    isPending={cancelRequest.isPending && cancelRequest.variables === req.id}
                    error={cancelRequest.variables === req.id ? cancelRequest.error : undefined}
                    onConfirm={async () => {
                      await cancelRequest.mutateAsync(req.id)
                      notify.success(`${formatLeavePeriod(leaveDatesOf(req))}の代休申請を取り消しました`)
                    }}
                  />
                )}
                {/* 承認済みの休暇の取消は、その休暇の種類の承認の設定に従う(承認不要: 直接取り消す、承認が必要: 取消を申請する)。 */}
                {req.status === 'approved' && (
                  <LeaveCancelAction
                    kind="compensatory"
                    requestId={req.id}
                    periodLabel={formatLeavePeriod(leaveDatesOf(req))}
                    leaveName={'代休'}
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
 * 自分の代休残数(付与)を確認し、消化申請・自分の申請一覧の取消を行う画面。
 * 付与は休日出勤の勤怠実績から自動導出されるため(App\Domain\CompensatoryLeave)、
 * 付与のCRUD・履歴画面・管理者向け画面はこの画面の対象外。
 * 有給休暇(MyPaidLeavePage)・特別休暇(MySpecialLeavePage)と同じく、日付を指定するか
 * 期間を指定するかを選んで複数日を1回の送信・1つの申請として申請できる(承認も1件)。
 */
export function MyCompensatoryLeavePage() {
  const { systemSettings } = useAppSettings()
  const { data, isLoading, error } = useMyCompensatoryLeaveGrants()
  const balanceQuery = useMyCompensatoryLeaveBalance()

  if (isLoading || balanceQuery.isLoading) return <LoadingState />
  if (error) return <ErrorMessage error={error} fallback="代休情報の取得に失敗しました。" />
  if (balanceQuery.error) return <ErrorMessage error={balanceQuery.error} fallback="代休残数の取得に失敗しました。" />

  const grants = data ?? []
  const balance = balanceQuery.data
  if (!balance) return <LoadingState />

  return (
    <div className="flex flex-col gap-6">
      <BackLink />
      <LeaveCancelFromResubmission
        kind="compensatory"
        leaveName={'代休'}
        approvalRequired={systemSettings.compensatory_leave_requires_approval}
      />
      <Card title="代休">
        <CompensatoryLeaveBalanceSummary balance={balance} />

        {grants.length === 0 ? (
          <EmptyState title="代休の付与はまだありません。" description="休日出勤の勤怠実績が確定すると、ここに一覧が表示されます。" />
        ) : (
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>出勤日</TableHead>
                <TableHead>失効日</TableHead>
                <TableHead>付与日数</TableHead>
                <TableHead>使用日数</TableHead>
                <TableHead>残日数</TableHead>
                <TableHead>残分</TableHead>
                <TableHead>状態</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              {grants.map((grant) => (
                <TableRow key={grant.id}>
                  <TableCell>{grant.work_date}</TableCell>
                  <TableCell>{grant.expires_on ?? '-'}</TableCell>
                  <TableCell>{grant.granted_days}</TableCell>
                  <TableCell>{grant.used_days}</TableCell>
                  <TableCell>{grant.remaining_days}</TableCell>
                  <TableCell>{formatMinutes(grant.remaining_minutes)}</TableCell>
                  <TableCell>{grant.is_provisional && <Badge tone="warning">仮</Badge>}</TableCell>
                </TableRow>
              ))}
            </TableBody>
          </Table>
        )}
        {grants.some((grant) => grant.is_provisional) && (
          <p className="mt-2 text-xs text-muted-foreground">「仮」の付与は月次勤怠の提出で確定します。</p>
        )}
      </Card>

      <Card title="代休を申請する">
        <CompensatoryLeaveRequestForm />
      </Card>

      <Card title="代休申請">
        <MyCompensatoryLeaveRequestList />
      </Card>
    </div>
  )
}
