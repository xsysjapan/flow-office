import { useEffect, useState } from 'react'
import { X } from 'lucide-react'
import { Link, useSearchParams } from 'react-router-dom'
import { BackLink } from '../../components/BackLink/BackLink'
import { useForwardState, useSearchParamsKeepingBackState } from '../../navigation/backState'
import { Badge } from '../../components/Badge/Badge'
import { Button } from '../../components/Button/Button'
import { Card } from '../../components/Card/Card'
import { ConfirmActionDialog } from '../../components/ConfirmActionDialog/ConfirmActionDialog'
import { RESUBMISSION_OF_PARAM } from '../../utils/resubmission'
import { LeaveReturnedNotice } from '../../components/LeaveReturnedNotice/LeaveReturnedNotice'
import { DatePicker } from '../../components/DatePicker/DatePicker'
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
import { UserPicker } from '../../components/UserPicker/UserPicker'
import type { PaidLeaveType } from '../../api/types'
import { useAppSettings } from '../../contexts/useAppSettings'
import {
  useCancelSpecialLeaveRequest,
  useCreateSpecialLeaveRequest,
  useMySpecialLeaveGrants,
  useMySpecialLeaveRequests,
  useSpecialLeaveTypes,
} from '../../hooks/useSpecialLeave'
import { isValidPageParam } from '../../utils/searchParamValidators'
import { notify } from '../../lib/notify'
import { paidLeaveRequestStatusLabel, paidLeaveTypeLabel } from '../../utils/statusLabels'
import { addDays } from '../../utils/weekDates'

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
  const to = range.to ?? range.from
  const dates: string[] = []
  let cursor = range.from
  while (cursor <= to) {
    dates.push(cursor)
    cursor = addDays(cursor, 1)
  }
  return dates
}

function SpecialLeaveRequestForm() {
  const { data: types } = useSpecialLeaveTypes()
  const activeTypes = (types ?? []).filter((type) => type.is_active)

  const { systemSettings } = useAppSettings()
  const approvalRequired = systemSettings.special_leave_requires_approval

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

  const [specialLeaveTypeId, setSpecialLeaveTypeId] = useState<number | undefined>(() => {
    const typeId = Number(searchParams.get('typeId'))
    return Number.isInteger(typeId) && typeId > 0 ? typeId : undefined
  })
  const [targetMode, setTargetMode] = useState<TargetDateMode>('dates')
  const [selectedDates, setSelectedDates] = useState<string[]>(() => initialDates)
  const [range, setRange] = useState<DateRangeValue | undefined>(undefined)
  const [leaveType, setLeaveType] = useState<PaidLeaveType>(() => initialLeaveType(searchParams.get('leaveType')))
  const [hours, setHours] = useState(() => searchParams.get('hours') ?? '')
  const [approverUserId, setApproverUserId] = useState<string | undefined>(() => searchParams.get('approver') ?? undefined)
  const [reason, setReason] = useState(() => searchParams.get('reason') ?? '')
  // 差し戻された申請の「申請し直す」から来たときの元のワークフローID(新しい申請に元への参照として渡す)。
  const [resubmissionOf, setResubmissionOf] = useState<string | undefined>(
    () => searchParams.get(RESUBMISSION_OF_PARAM) ?? undefined,
  )

  const createRequest = useCreateSpecialLeaveRequest(approvalRequired)

  const targetDates = targetMode === 'range' ? enumerateRange(range) : selectedDates
  const isMultiDay = targetDates.length > 1
  const effectiveLeaveType: PaidLeaveType = isMultiDay ? 'full' : leaveType

  // 描く項目と同じ条件で、項目の下に出す422のキーを組み立てる(複数日は取得単位・時間の入力を描かない)。
  const { of, rest } = fieldErrors(createRequest.error, [
    'special_leave_type_id',
    'target_date',
    'reason',
    ...(!isMultiDay ? (['leave_type'] as const) : []),
    ...(!isMultiDay && leaveType === 'hourly' ? (['hours'] as const) : []),
    ...(approvalRequired ? (['approver_user_id'] as const) : []),
  ] as const)

  const canSubmit =
    Boolean(specialLeaveTypeId) &&
    targetDates.length > 0 &&
    (!approvalRequired || approverUserId) &&
    (isMultiDay || effectiveLeaveType !== 'hourly' || Number(hours) > 0)

  const disabledReason = !specialLeaveTypeId
    ? '特別休暇の種類を選択してください。'
    : targetDates.length === 0
      ? '対象日を1つ以上選択してください。'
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
    if (!specialLeaveTypeId) return
    if (approvalRequired && !approverUserId) return
    if (targetDates.length === 0) return

    // 複数日をまとめて申請する場合、承認者が1回の操作でまとめて承認できるよう
    // 同じrequest_group_idを全日分に渡す(単日申請では付与しない)。
    const requestGroupId = isMultiDay ? crypto.randomUUID() : undefined

    let successCount = 0
    for (const targetDate of targetDates) {
      try {
        // eslint-disable-next-line no-await-in-loop
        await createRequest.mutateAsync({
          special_leave_type_id: specialLeaveTypeId,
          target_date: targetDate,
          leave_type: effectiveLeaveType,
          hours: effectiveLeaveType === 'hourly' ? Number(hours) : undefined,
          approver_user_id: approverUserId || undefined,
          reason: reason || undefined,
          request_group_id: requestGroupId,
          resubmission_of: resubmissionOf,
        })
        successCount++
      } catch {
        break
      }
    }

    if (successCount > 0) notify.success(`${successCount}日分の特別休暇申請を送信しました`)
    if (successCount === targetDates.length) resetForm()
  }

  return (
    <div className="flex flex-col gap-4">
      {rest != null && <ErrorMessage error={rest} />}

      <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
        <FormField label="特別休暇の種類" htmlFor="special-leave-type" required error={of('special_leave_type_id')}>
          <NativeSelect
            id="special-leave-type"
            value={specialLeaveTypeId ?? ''}
            onChange={(e) => setSpecialLeaveTypeId(e.target.value ? Number(e.target.value) : undefined)}
          >
            <option value="">選択してください</option>
            {activeTypes.map((type) => (
              <option key={type.id} value={type.id}>
                {type.name}
              </option>
            ))}
          </NativeSelect>
        </FormField>

        <FormField label="対象日の指定方法" htmlFor="special-leave-target-mode">
          <NativeSelect
            id="special-leave-target-mode"
            value={targetMode}
            onChange={(e) => setTargetMode(e.target.value as TargetDateMode)}
          >
            <option value="dates">日付を指定</option>
            <option value="range">期間を指定</option>
          </NativeSelect>
        </FormField>

        {targetMode === 'dates' ? (
          <FormField label="対象日" htmlFor="special-leave-target-date" required error={of('target_date')}>
            <div className="flex flex-col gap-2">
              <DatePicker id="special-leave-target-date" value={undefined} onChange={addDate} />
              {selectedDates.length > 0 && (
                <ul className="flex flex-wrap gap-1.5">
                  {selectedDates.map((selectedDate) => (
                    <li
                      key={selectedDate}
                      className="inline-flex items-center gap-1 rounded-md border border-border bg-muted/30 py-1 pr-1 pl-2 text-sm text-foreground"
                    >
                      {selectedDate}
                      <button
                        type="button"
                        aria-label={`${selectedDate}を削除`}
                        className="rounded-sm p-0.5 text-muted-foreground hover:bg-accent hover:text-foreground"
                        onClick={() => removeDate(selectedDate)}
                      >
                        <X className="size-3.5" aria-hidden="true" />
                      </button>
                    </li>
                  ))}
                </ul>
              )}
            </div>
          </FormField>
        ) : (
          <FormField label="対象日(期間)" htmlFor="special-leave-target-range" required error={of('target_date')}>
            <DateRangePicker id="special-leave-target-range" value={range} onChange={setRange} />
          </FormField>
        )}

        {isMultiDay ? (
          <p className="text-xs text-muted-foreground sm:col-span-2">
            複数日をまとめて申請する場合、取得単位は全休固定になります。
          </p>
        ) : (
          <FormField label="取得単位" htmlFor="special-leave-leave-type" required error={of('leave_type')}>
            <NativeSelect
              id="special-leave-leave-type"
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
          <FormField label="取得時間" htmlFor="special-leave-hours" required error={of('hours')}>
            <Input
              id="special-leave-hours"
              type="number"
              min="0.5"
              step="0.5"
              value={hours}
              onChange={(e) => setHours(e.target.value)}
            />
          </FormField>
        )}

        {approvalRequired ? (
          <FormField label="承認者" htmlFor="special-leave-approver" required error={of('approver_user_id')}>
            <UserPicker id="special-leave-approver" value={approverUserId} onChange={setApproverUserId} />
          </FormField>
        ) : (
          <p className="text-xs text-muted-foreground sm:col-span-2">
            現在の設定では特別休暇申請に承認は不要です。申請すると同時に確定します。
          </p>
        )}

        <FormField label="理由(任意)" htmlFor="special-leave-reason" error={of('reason')}>
          <Input id="special-leave-reason" value={reason} onChange={(e) => setReason(e.target.value)} />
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

function MySpecialLeaveRequestList() {
  const [searchParams, setSearchParams] = useSearchParamsKeepingBackState()
  const requestPageParam = searchParams.get('requestPage')
  const requestPage = isValidPageParam(requestPageParam) ? Number(requestPageParam) : 1
  const { data, isLoading, error } = useMySpecialLeaveRequests({ page: requestPage })
  const cancelRequest = useCancelSpecialLeaveRequest()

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
  if (error) return <ErrorMessage error={error} fallback="特別休暇申請の取得に失敗しました。" />

  const requests = data?.data ?? []

  if (data?.meta.total === 0) {
    return <EmptyState title="特別休暇申請はまだありません。" description="特別休暇を申請すると、ここに一覧が表示されます。" />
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
          const { label, tone } = paidLeaveRequestStatusLabel(req.status)
          return (
            <li key={req.id} className="flex items-center justify-between gap-3 py-3">
              <div className="flex items-center gap-4 text-sm">
                <span className="text-foreground">{req.target_date}</span>
                <span className="text-muted-foreground">{req.special_leave_type_name}</span>
                <span className="text-muted-foreground">{paidLeaveTypeLabel(req.leave_type)}</span>
                <span className="text-muted-foreground">{req.requested_days}日</span>
                <Badge tone={tone}>{label}</Badge>
              </div>
              <div className="flex flex-col items-end gap-2">
                {req.status === 'returned' && <LeaveReturnedNotice workflowRequestId={req.workflow_request_id} />}
                {/* 取消は元に戻せない操作(SKILL.md §2.12)のため、ConfirmActionDialogで結果を確認させる
                    (WorkflowRequestDetailPageの取消確認と同じ扱い)。差戻しは終わりの結果なので取消できない。 */}
                {req.status === 'submitted' && (
                  <ConfirmActionDialog
                    triggerLabel="取消"
                    triggerVariant="secondary"
                    title={`${req.target_date}の特別休暇申請を取り消しますか?`}
                    description="この操作は元に戻せません。申請は取消状態になります。"
                    confirmLabel="取消する"
                    isPending={cancelRequest.isPending && cancelRequest.variables === req.id}
                    error={cancelRequest.variables === req.id ? cancelRequest.error : undefined}
                    onConfirm={async () => {
                      await cancelRequest.mutateAsync(req.id)
                      notify.success(`${req.target_date}の特別休暇申請を取り消しました`)
                    }}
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
 * 特別休暇の残高確認・申請。有給休暇(MyPaidLeavePage)と同じ申請・承認・消化のUXだが、
 * 種別ごと(誕生日休暇など)に残高を管理する点が異なる。
 */
export function MySpecialLeavePage() {
  const forwardState = useForwardState()
  const { data, isLoading, error } = useMySpecialLeaveGrants()

  if (isLoading) return <LoadingState />
  if (error) return <ErrorMessage error={error} fallback="特別休暇情報の取得に失敗しました。" />

  const grants = data ?? []
  const remainingByType = new Map<string, number>()
  for (const grant of grants) {
    const typeName = grant.special_leave_type_name ?? `種別#${grant.special_leave_type_id}`
    remainingByType.set(typeName, (remainingByType.get(typeName) ?? 0) + grant.remaining_days)
  }

  return (
    <div className="flex flex-col gap-6">
      <BackLink />
      <Card
        title="特別休暇"
        actions={
          <Button asChild variant="secondary">
            <Link to="/special-leave/history" state={forwardState}>履歴を見る</Link>
          </Button>
        }
      >
        {remainingByType.size === 0 ? (
          <EmptyState title="特別休暇の付与はまだありません。" description="特別休暇が付与されると、ここに一覧が表示されます。" />
        ) : (
          <ul className="mb-4 flex flex-wrap gap-x-6 gap-y-1 text-sm text-foreground">
            {[...remainingByType.entries()].map(([typeName, remaining]) => (
              <li key={typeName}>
                {typeName}: 残り<strong className="mx-1 font-semibold">{remaining}</strong>日
              </li>
            ))}
          </ul>
        )}

        {grants.length > 0 && (
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>種別</TableHead>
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
                  <TableCell>{grant.special_leave_type_name}</TableCell>
                  <TableCell>{grant.granted_on}</TableCell>
                  <TableCell>{grant.expires_on ?? 'なし'}</TableCell>
                  <TableCell>{grant.granted_days}</TableCell>
                  <TableCell>{grant.used_days}</TableCell>
                  <TableCell>{grant.remaining_days}</TableCell>
                  <TableCell className="whitespace-normal min-w-48 text-muted-foreground">{grant.grant_reason ?? '-'}</TableCell>
                </TableRow>
              ))}
            </TableBody>
          </Table>
        )}
      </Card>

      <Card title="特別休暇を申請する">
        <SpecialLeaveRequestForm />
      </Card>

      <Card title="特別休暇申請">
        <MySpecialLeaveRequestList />
      </Card>
    </div>
  )
}
