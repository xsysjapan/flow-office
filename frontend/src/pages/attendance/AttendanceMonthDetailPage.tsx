import { useState } from 'react'
import { ChevronLeft, ChevronRight } from 'lucide-react'
import { Link, useNavigate, useParams, useSearchParams } from 'react-router-dom'
import { BackLink } from '../../components/BackLink/BackLink'
import { useBackTarget, useForwardState, useKeepBackState } from '../../navigation/backState'
import { useAuth } from '../../auth/useAuth'
import { useAppSettings } from '../../contexts/useAppSettings'
import { AttendanceCalculationSummary } from '../../components/AttendanceCalculationSummary/AttendanceCalculationSummary'
import { AttendanceDayRow } from '../../components/AttendanceDayRow/AttendanceDayRow'
import { AttendanceSelectionActionBar } from '../../components/AttendanceSelectionActionBar/AttendanceSelectionActionBar'
import { Badge } from '../../components/Badge/Badge'
import { Button } from '../../components/Button/Button'
import { Card } from '../../components/Card/Card'
import { fieldErrors } from '../../utils/fieldErrors'
import { ErrorMessage } from '../../components/ErrorMessage/ErrorMessage'
import { FormField } from '../../components/FormField/FormField'
import { notify } from '../../lib/notify'
import { LoadingState } from '../../components/LoadingState/LoadingState'
import { MonthlyAttendanceBulkEntryModal } from '../../components/MonthlyAttendanceBulkEntryModal/MonthlyAttendanceBulkEntryModal'
import { ApproverPicker } from '../../components/ApproverPicker/ApproverPicker'
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '../../components/ui/dialog'
import { useAttendanceMonth, useSubmitMonth } from '../../hooks/useAttendance'
import { useRequestTypes } from '../../hooks/useRequestTypes'
import { useSpecialLeaveTypes } from '../../hooks/useSpecialLeave'
import { dayWarnings } from '../../utils/attendanceDayWarnings'
import { employmentYearMonths } from '../../utils/employmentPeriod'
import {
  attendanceDayOffBadges,
  attendanceMonthStatusLabel,
  businessReturnedWord,
  legalHolidayWarningLabel,
  type StatusMeta,
} from '../../utils/statusLabels'
import { RESUBMISSION_OF_PARAM, rejectedOriginOf } from '../../utils/resubmission'
import { ResubmissionBanner } from '../../components/ResubmissionBanner/ResubmissionBanner'
import { useWorkflowRequest } from '../../hooks/useWorkflowRequests'
import { datesInMonth, formatDate } from '../../utils/weekDates'

/**
 * 在籍期間内の全月を前後移動の対象にする。月別の働き方割当や実績の有無は、
 * 月次勤怠の閲覧可否に影響しない。
 */
function useNavigableYearMonths(yearMonth: string) {
  const { user } = useAuth()
  const currentYearMonth = formatDate(new Date()).slice(0, 7)

  const navigable = employmentYearMonths(user?.hire_date, user?.termination_date, currentYearMonth)

  const prevMonth = [...navigable].reverse().find((ym) => ym < yearMonth)
  const nextMonth = navigable.find((ym) => ym > yearMonth)

  return { prevMonth, nextMonth }
}

function MonthNav({ yearMonth, canSubmit }: { yearMonth: string; canSubmit: boolean }) {
  const navigate = useNavigate()
  const keepState = useKeepBackState()
  const backTarget = useBackTarget()
  const { prevMonth, nextMonth } = useNavigableYearMonths(yearMonth)
  const currentYearMonth = formatDate(new Date()).slice(0, 7)

  return (
    <div className="flex gap-2">
      <Button
        variant="secondary"
        size="icon"
        title={prevMonth ? '前月' : '入社月より前の月には移動できません'}
        aria-label="前月"
        disabled={!prevMonth}
        onClick={() => prevMonth && navigate(`/attendance/months/${prevMonth}`, { state: keepState })}
      >
        <ChevronLeft aria-hidden="true" />
      </Button>
      {yearMonth === currentYearMonth ? (
        <Button variant="secondary" disabled>
          今月
        </Button>
      ) : (
        <Button asChild variant="secondary">
          <Link to={`/attendance/months/${currentYearMonth}`} state={keepState}>今月</Link>
        </Button>
      )}
      <Button
        variant="secondary"
        size="icon"
        title={nextMonth ? '次月' : '退社月または今月より先の月には移動できません'}
        aria-label="次月"
        disabled={!nextMonth}
        onClick={() => nextMonth && navigate(`/attendance/months/${nextMonth}`, { state: keepState })}
      >
        <ChevronRight aria-hidden="true" />
      </Button>
      {!backTarget && (
        <Button asChild variant="secondary">
          <Link to="/attendance/months">月の一覧</Link>
        </Button>
      )}
      {canSubmit && <SubmitMonthDialog yearMonth={yearMonth} />}
    </div>
  )
}

/** 'YYYY-MM' を通知文言の「8月」に直す。 */
function monthLabel(yearMonth: string): string {
  return `${Number(yearMonth.split('-')[1])}月`
}

/** 「提出する」押下で開き、提出先の承認者を選んでから確定するモーダル。 */
function SubmitMonthDialog({ yearMonth }: { yearMonth: string }) {
  const { systemSettings } = useAppSettings()
  const approvalRequired = systemSettings.attendance_requires_approval

  const [isOpen, setIsOpen] = useState(false)
  const [approverUserId, setApproverUserId] = useState<string | undefined>(undefined)
  // 差し戻された月次勤怠の「申請し直す」から来たとき、元のワークフローIDを新しい申請に渡す。
  const [searchParams] = useSearchParams()
  const submitMonth = useSubmitMonth(yearMonth, searchParams.get(RESUBMISSION_OF_PARAM) ?? undefined)
  // 承認者の入力は承認が必要なときだけ描くので、fields も同じ条件で組み立てる。
  const submitErrors = fieldErrors(submitMonth.error, approvalRequired ? (['approver_user_id'] as const) : [])

  return (
    <Dialog
      open={isOpen}
      onOpenChange={(open) => {
        setIsOpen(open)
        if (open) {
          setApproverUserId(undefined)
          submitMonth.reset()
        }
      }}
    >
      <Button onClick={() => setIsOpen(true)}>提出する</Button>
      <DialogContent>
        <DialogHeader>
          <DialogTitle>月次勤怠を提出しますか?</DialogTitle>
          <DialogDescription>
            {yearMonth} の月次勤怠を提出します。
            {approvalRequired
              ? '提出先の承認者を選んでください。提出すると、承認・差戻しされるまでこの月の日次勤怠・打刻ログは編集できなくなります。対象月に有給申請がある場合は、先に有給申請の承認を完了してください。'
              : '現在の設定では承認者の指定は不要です。提出すると同時に確定します。'}
          </DialogDescription>
        </DialogHeader>
        {approvalRequired && (
          <div>
            <FormField label="承認者" htmlFor="approver" required error={submitErrors.of('approver_user_id')}>
              <ApproverPicker id="approver" value={approverUserId} onChange={setApproverUserId} />
            </FormField>
          </div>
        )}
        {submitMonth.error && <ErrorMessage error={submitErrors.rest} />}
        <DialogFooter>
          <Button variant="secondary" onClick={() => setIsOpen(false)}>
            キャンセル
          </Button>
          <Button
            isLoading={submitMonth.isPending}
            disabled={approvalRequired && !approverUserId}
            onClick={() =>
              submitMonth.mutate(approverUserId, {
                onSuccess: () => {
                  notify.success(`${monthLabel(yearMonth)}の勤怠を提出しました`)
                  setIsOpen(false)
                },
              })
            }
          >
            提出する
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}

/**
 * UC-A007: 月次勤怠を確認する。日別の内訳を一覧表示し、問題がある日は行を選んで
 * 日次画面(実績の作成・編集・打刻履歴)に遷移できる(オブジェクト指向UI)。
 * 前月・次月への移動は在籍期間内の全月で行える。
 *
 * 「選択」ボタンでiOS Mailライクな選択モードに入ると、各行がチェックボックス表示になり、
 * 複数日を選んで有給休暇・特別休暇・代休の申請へまとめて遷移できる(選択した日は
 * `?dates=`にカンマ区切りで渡し、各申請画面側でプレフィルする)。
 */
export function AttendanceMonthDetailPage() {
  const { user } = useAuth()
  const { yearMonth } = useParams<{ yearMonth: string }>()
  const forwardState = useForwardState()
  const [selectionMode, setSelectionMode] = useState(false)
  const [selectedDates, setSelectedDates] = useState<Set<string>>(new Set())
  const { data, isLoading, error } = useAttendanceMonth(yearMonth ?? '')
  const { data: specialLeaveTypes } = useSpecialLeaveTypes(
    user?.effective_features === undefined || user.effective_features.includes('paid_leave.requests'),
  )
  const hasSpecialLeaveTypes = (specialLeaveTypes ?? []).some((type) => type.is_active)
  const workflowEnabled = user?.effective_features === undefined || user.effective_features.includes('workflow.requests')
  const { data: requestTypes } = useRequestTypes(false, workflowEnabled)
  const revertType = requestTypes?.find((type) => type.code === 'attendance_confirmation_revert')
  // 元の申請が却下されたときは、前回の却下理由を出す(再申請の案内)。月の理由は month.is_rejection で「却下理由」/「差戻し理由」を分ける。
  const [searchParams] = useSearchParams()
  const resubmissionOf = searchParams.get(RESUBMISSION_OF_PARAM) ?? ''
  const rejectedOrigin = rejectedOriginOf(useWorkflowRequest(resubmissionOf).data)

  if (!yearMonth) return null

  const month = data?.month
  const monthMeta = month ? attendanceMonthStatusLabel(month.status, month.is_rejection) : null
  const currentYearMonth = formatDate(new Date()).slice(0, 7)
  // attendance_monthsの行は初回提出時に初めて作られるため、month === null(取得済みで
  // レコード無し)は「未提出」を意味する。month === undefined(取得中)はまだ判定できない
  // ため、提出ボタンはナビにあり isLoading では隠れないので明示的に除外する。
  const canSubmit =
    !isLoading &&
    yearMonth <= currentYearMonth &&
    (month === null || month?.status === 'not_submitted' || month?.status === 'returned')
  const bulkEntryLocked = month != null && (month.status === 'submitted' || month.status === 'approved' || month.status === 'closed')
  const daysByDate = new Map((data?.days ?? []).map((day) => [day.work_date, day]))
  const scheduleByDate = new Map((data?.schedule ?? []).map((entry) => [entry.work_date, entry]))
  const dates = datesInMonth(yearMonth)
  const dayOffBadgesByDate: Record<string, StatusMeta[]> = {}
  for (const date of dates) {
    const badges = attendanceDayOffBadges(scheduleByDate.get(date), daysByDate.get(date)?.leaves)
    if (badges.length > 0) dayOffBadgesByDate[date] = badges
  }
  const today = formatDate(new Date())

  function toggleDate(date: string) {
    setSelectedDates((prev) => {
      const next = new Set(prev)
      if (next.has(date)) next.delete(date)
      else next.add(date)
      return next
    })
  }

  function exitSelectionMode() {
    setSelectionMode(false)
    setSelectedDates(new Set())
  }

  const sortedSelectedDates = Array.from(selectedDates).sort()
  const datesQuery = sortedSelectedDates.join(',')

  return (
    <div className="flex flex-col gap-6">
      <BackLink />
      {rejectedOrigin && <ResubmissionBanner originId={resubmissionOf} rejected={rejectedOrigin} />}
      <Card
        title={`${yearMonth.split('-')[0]}年${Number(yearMonth.split('-')[1])}月の勤怠`}
        actions={monthMeta && <Badge tone={monthMeta.tone}>{monthMeta.label}</Badge>}
        navigation={<MonthNav yearMonth={yearMonth} canSubmit={canSubmit} />}
      >
        <p className="mb-3 text-sm text-muted-foreground">{yearMonth}</p>

        {isLoading ? (
          <LoadingState />
        ) : error ? (
          <ErrorMessage error={error} fallback="月次勤怠の取得に失敗しました。" />
        ) : (
          <>
        {month && (month.legal_holiday_warnings.length > 0 || month.compensatory_leave_warnings.length > 0) && (
          <div className="mb-3 flex flex-wrap gap-2">
            {month.legal_holiday_warnings.map((warning) => (
              <Badge key={`${warning.rule}-${warning.period_start}`} tone="warning">
                {legalHolidayWarningLabel(warning)}
              </Badge>
            ))}
            {month.compensatory_leave_warnings.map((warning, index) => (
              <Badge key={`compensatory-${index}`} tone="warning" className="whitespace-normal">
                {warning}
              </Badge>
            ))}
          </div>
        )}

        {month?.status === 'returned' && month.return_comment && (
          <div className="mb-3 rounded-md border border-warning/40 bg-warning/10 p-3 text-sm text-foreground">
            {businessReturnedWord(month.is_rejection)}理由: {month.return_comment}
          </div>
        )}

        {month?.status === 'not_submitted' && month.revert_comment && (
          <div className="mb-3 rounded-md border border-warning/40 bg-warning/10 p-3 text-sm text-foreground">
            未提出に戻した理由: {month.revert_comment}
          </div>
        )}

        {month?.status === 'approved' && workflowEnabled && revertType && (
          <div className="mb-3 rounded-md border border-border bg-muted p-3 text-sm text-foreground">
            <p>この月は承認済みのため編集できません。日次実績の修正が必要な場合は、勤怠確定取消依頼を申請してください（承認されると未提出に戻ります）。</p>
            <Button asChild size="sm" variant="secondary" className="mt-2">
              <Link
                state={forwardState}
                to={`/requests/new?${new URLSearchParams({
                  type: 'attendance_confirmation_revert',
                  target_year_month: yearMonth,
                  title: `${revertType.name}（${yearMonth}）`,
                })}`}
              >
                確定取消を依頼する
              </Link>
            </Button>
          </div>
        )}

        {(data?.weekly_overtime_reference ?? []).filter((week) => (week.unallocated_weekly_statutory_excess_overtime_minutes ?? 0) > 0).map((week) => (
          <div key={week.week_start_date} className="mb-3 rounded-md border border-warning/40 bg-warning/10 p-3 text-sm text-foreground">
            <p>週40時間超の法定外労働時間が{week.unallocated_weekly_statutory_excess_overtime_minutes}分未振分です（{week.week_start_date}〜{week.week_end_date}）。</p>
            <Button asChild size="sm" variant="secondary" className="mt-2">
              <Link to={`/attendance/week?start=${week.week_start_date}`} state={forwardState}>週次勤怠で振り分ける</Link>
            </Button>
          </div>
        ))}

        {data?.monthly_calculation_totals && (
          <div className="mt-4 border-t border-border pt-4">
            <AttendanceCalculationSummary
              title="今月の集計"
              totals={data.monthly_calculation_totals}
              statutoryExcessOver60hMinutes={data.monthly_calculation_totals.statutory_excess_overtime_over_60h_minutes}
              weeklyStatutoryExcessOvertimeMinutes={data.monthly_calculation_totals.weekly_statutory_excess_overtime_minutes}
              absenceDays={data.monthly_calculation_totals.absence_days ?? 0}
              specialLeaveBreakdown={data.special_leave_breakdown}
              prescribedWorkDays={data.monthly_calculation_totals.prescribed_work_days}
              prescribedWorkMinutes={data.monthly_calculation_totals.scheduled_prescribed_work_minutes}
              showAllLeaveTotals
            />
          </div>
        )}
          </>
        )}
      </Card>

      {!isLoading && !error && (
        <Card
          title="日別の内訳"
          actions={
            selectionMode ? (
              // モバイル幅ではタイトルとの横並び(flex-wrap)に任せると、選択件数+ボタン群の
              // 幅がタイトルを圧迫してタイトルの文字が中途半端に折り返される崩れが起きるため、
              // `sm`未満ではここではなく直下(Cardの子要素側)に独立したブロックとして表示する。
              <div className="hidden sm:block">
                <AttendanceSelectionActionBar
                  selectedCount={selectedDates.size}
                  hasSpecialLeaveTypes={hasSpecialLeaveTypes}
                  datesQuery={datesQuery}
                  onCancel={exitSelectionMode}
                />
              </div>
            ) : (
              <div className="flex items-center gap-3">
                <Button variant="secondary" onClick={() => setSelectionMode(true)}>
                  選択
                </Button>
                <MonthlyAttendanceBulkEntryModal
                  yearMonth={yearMonth}
                  disabled={bulkEntryLocked}
                  dayOffBadgesByDate={dayOffBadgesByDate}
                />
              </div>
            )
          }
        >
          {selectionMode && (
            <div className="mb-3 sm:hidden">
              <AttendanceSelectionActionBar
                selectedCount={selectedDates.size}
                hasSpecialLeaveTypes={hasSpecialLeaveTypes}
                datesQuery={datesQuery}
                onCancel={exitSelectionMode}
              />
            </div>
          )}
          <ul className="divide-y divide-border">
            {dates.map((date) => (
              <AttendanceDayRow
                key={date}
                date={date}
                day={daysByDate.get(date)}
                schedule={scheduleByDate.get(date)}
                warnings={dayWarnings(date, daysByDate.get(date), today)}
                selectionMode={selectionMode}
                selected={selectedDates.has(date)}
                onToggleSelected={toggleDate}
              />
            ))}
          </ul>
        </Card>
      )}
    </div>
  )
}
