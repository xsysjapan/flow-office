import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import * as attendanceApi from '../../api/attendance'
import { ApiError } from '../../api/client'
import * as requestTypesApi from '../../api/requestTypes'
import * as userWorkStyleAssignmentsApi from '../../api/userWorkStyleMonthlyAssignments'
import * as usersApi from '../../api/users'
import * as workflowRequestsApi from '../../api/workflowRequests'
import type {
  AttendanceDay,
  AttendanceMonth,
  AttendanceMonthlyCalculationTotals,
  Paginated,
  RequestType,
  User,
  WorkflowRequest,
} from '../../api/types'
import { AppSettingsContext } from '../../contexts/AppSettingsContext'
import { AttendanceMonthDetailPage } from './AttendanceMonthDetailPage'
import { notify } from '../../lib/notify'

vi.mock('../../lib/notify', () => ({ notify: { success: vi.fn() } }))

const yearMonth = '2026-07'

const zeroMonthlyCalculationTotals: AttendanceMonthlyCalculationTotals = {
  work_minutes: 0,
  payroll_work_minutes: 0,
  prescribed_work_minutes: 0,
  statutory_within_overtime_minutes: 0,
  statutory_excess_overtime_minutes: 0,
  statutory_excess_overtime_within_60h_minutes: 0,
  statutory_excess_overtime_over_60h_minutes: 0,
  weekly_statutory_excess_overtime_minutes: 0,
  late_night_work_minutes: 0,
  late_night_prescribed_work_minutes: 0,
  late_night_statutory_within_overtime_minutes: 0,
  late_night_statutory_excess_overtime_minutes: 0,
  legal_holiday_work_minutes: 0,
  prescribed_holiday_work_minutes: 0,
  late_night_legal_holiday_work_minutes: 0,
  late_night_prescribed_holiday_work_minutes: 0,
}

const currentUser: User = {
  id: 'user-1',
  name: '本人太郎',
  email: 'taro@example.com',
  department: null,
  job_title: null,
  employment_status: 'active',
  hire_date: '2026-01-15',
  last_login_at: null,
}

// useAuthをモックしているため、利用者の差し替えはこの可変参照で行う(既定はcurrentUser)。
const authState = vi.hoisted(() => ({ user: undefined as User | undefined }))

vi.mock('../../auth/useAuth', () => ({
  useAuth: () => ({ user: authState.user }),
}))

const revertType: RequestType = {
  id: '00000000-0000-4000-8000-000000000002',
  code: 'attendance_confirmation_revert',
  name: '勤怠確定取消依頼',
  description: null,
  form_schema: [
    { key: 'target_year_month', label: '対象年月', type: 'text', required: true },
    { key: 'reason', label: '取消理由', type: 'text', required: true },
  ],
  requires_attachment: false,
  attachment_max_size_kb: null,
  attachment_allowed_extensions: null,
  eligible_role_codes: null,
  requires_backoffice_task: false,
  backoffice_task_type: null,
  backoffice_department: null,
  allowed_status_transitions: null,
  is_active: true,
}

const approver: User = {
  id: 'approver-1',
  name: '承認者花子',
  email: 'hanako@example.com',
  department: null,
  job_title: null,
  employment_status: 'active',
  last_login_at: null,
}

const paginatedApprover: Paginated<User> = {
  data: [approver],
  meta: { current_page: 1, last_page: 1, total: 1 },
  links: { next: null, prev: null },
}

const notSubmittedMonth: AttendanceMonth = {
  workflow_request_id: null,
  id: 'month-1',
  user_id: 'user-1',
  year_month: yearMonth,
  status: 'not_submitted',
  submitted_at: null,
  approved_at: null,
  returned_at: null,
  return_comment: null,
  revert_comment: null,
  closed_at: null,
  snapshot: null,
  legal_holiday_warnings: [],
  compensatory_leave_warnings: [],
}

const dayRecord: AttendanceDay = {
  id: 'day-1',
  user_id: 'user-1',
  work_date: '2026-07-01',
  status: 'clocked_out',
  actual_start_at: '2026-07-01T09:00:00+09:00',
  actual_end_at: '2026-07-01T18:00:00+09:00',
  work_type: null,
  note: null,
  is_locked: false,
  breaks: [],
  calculation: null,
}

function renderPage(
  initialYearMonth = yearMonth,
  attendanceRequiresApproval = true,
  initialState?: unknown,
  search = '',
) {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(
    <QueryClientProvider client={queryClient}>
      <AppSettingsContext.Provider
        value={{
          systemSettings: {
            paid_leave_requires_approval: true,
            special_leave_requires_approval: true,
            shift_swap_requires_approval: true,
            attendance_requires_approval: attendanceRequiresApproval,
            expense_claim_requires_approval: true,
            compensatory_leave_requires_approval: true,
            default_timezone: 'Asia/Tokyo',
            default_work_style_id: null,
            default_work_style: null,
            attendance_submission_deadline_day: 5,
            attendance_month_close_deadline_day: 10,
          },
          isLoading: false,
        }}
      >
        <MemoryRouter initialEntries={[{ pathname: `/attendance/months/${initialYearMonth}`, search, state: initialState }]}>
          <Routes>
            <Route path="/attendance/months/:yearMonth" element={<AttendanceMonthDetailPage />} />
          </Routes>
        </MemoryRouter>
      </AppSettingsContext.Provider>
    </QueryClientProvider>,
  )
}

/** 「申請し直す」の元の月次勤怠の申請。却下のときは前回の却下理由を出し、業務の差戻し理由は出さない。 */
const originWorkflowRequest: WorkflowRequest = {
  id: 'wf-1',
  title: '勤怠の提出',
  status: 'rejected',
  form_data: {},
  approver,
  submitted_at: null,
  approved_at: null,
  returned_at: null,
  cancelled_at: null,
  rejected_at: '2026-08-02T00:00:00+09:00',
  rejection_reason: '打刻漏れの説明が不足しています',
  created_at: null,
}

describe('AttendanceMonthDetailPage', () => {
  beforeEach(() => {
    vi.mocked(notify.success).mockClear()
  })

  beforeEach(() => {
    vi.restoreAllMocks()
    vi.useFakeTimers({ shouldAdvanceTime: true })
    vi.setSystemTime(new Date('2026-07-15T12:00:00+09:00'))
    authState.user = currentUser
    vi.spyOn(userWorkStyleAssignmentsApi, 'fetchUserWorkStyleMonthlyAssignments').mockResolvedValue([])
    vi.spyOn(requestTypesApi, 'fetchRequestTypes').mockResolvedValue([revertType])
  })

  afterEach(() => vi.useRealTimers())

  it('shows the days of the month with links to each day page', async () => {
    vi.spyOn(attendanceApi, 'fetchMonth').mockResolvedValue({
      days: [dayRecord],
      month: notSubmittedMonth,
      flex_settlement_summary: null,
      monthly_calculation_totals: zeroMonthlyCalculationTotals,
    })

    renderPage()

    expect(await screen.findByText('2026-07-01(水)')).toBeInTheDocument()
    const link = screen.getByText('2026-07-01(水)').closest('a')
    expect(link).toHaveAttribute('href', '/attendance/days/2026-07-01')
    expect(screen.getByRole('heading', { name: '日別の内訳' })).toBeInTheDocument()
    expect(screen.getAllByText('未入力').length).toBeGreaterThan(0)
  })

  it('shows the monthly calculation totals summary', async () => {
    vi.spyOn(attendanceApi, 'fetchMonth').mockResolvedValue({
      days: [dayRecord],
      month: notSubmittedMonth,
      flex_settlement_summary: null,
      monthly_calculation_totals: {
        ...zeroMonthlyCalculationTotals,
        work_minutes: 2820,
        prescribed_work_minutes: 2400,
        prescribed_statutory_within_work_minutes: 2400,
        non_prescribed_statutory_within_work_minutes: 60,
        prescribed_statutory_excess_work_minutes: 0,
        non_prescribed_statutory_excess_work_minutes: 360,
        statutory_within_overtime_minutes: 60,
        statutory_excess_overtime_minutes: 360,
        statutory_excess_overtime_over_60h_minutes: 30,
      },
    })

    renderPage()

    expect(await screen.findByText('今月の集計')).toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: '詳しく表示' }))
    expect(screen.getByText('所定内法定内労働時間')).toBeInTheDocument()
    expect(screen.getByText('40時間')).toBeInTheDocument()
    expect(screen.getByText('1時間')).toBeInTheDocument()
    expect(screen.getByText('6時間')).toBeInTheDocument()
    expect(screen.getByText('30分')).toBeInTheDocument()
  })

  it('shows the monthly absence and paid-leave summary (欠勤日数・有給日数・有給時間・特別休暇時間)', async () => {
    vi.spyOn(attendanceApi, 'fetchMonth').mockResolvedValue({
      days: [dayRecord],
      month: notSubmittedMonth,
      flex_settlement_summary: null,
      monthly_calculation_totals: {
        ...zeroMonthlyCalculationTotals,
        absence_days: 1,
        absence_minutes: 480,
        paid_leave_days: 1.5,
        paid_leave_minutes: 120,
        special_leave_days: 1,
        special_leave_minutes: 60,
      },
    })

    renderPage()

    await screen.findByText('今月の集計')
    await userEvent.click(screen.getByRole('button', { name: '詳しく表示' }))
    expect(await screen.findByText('欠勤日数')).toBeInTheDocument()
  expect(screen.getByText('欠勤日数').nextElementSibling).toHaveTextContent('1日')
    expect(screen.getByText('欠勤時間')).toBeInTheDocument()
    expect(screen.getByText('有給日数')).toBeInTheDocument()
    expect(screen.getByText('1.5日')).toBeInTheDocument()
    expect(screen.getByText('有給時間(時間単位)')).toBeInTheDocument()
    expect(screen.getByText('特別休暇日数')).toBeInTheDocument()
    expect(screen.getByText('特別休暇日数').nextElementSibling).toHaveTextContent('1日')
    expect(screen.getByText('特別休暇時間')).toBeInTheDocument()
    expect(screen.getByText('1時間')).toBeInTheDocument()
  })

  it('shows a submit control for a not_submitted month', async () => {
    vi.spyOn(attendanceApi, 'fetchMonth').mockResolvedValue({
      days: [],
      month: notSubmittedMonth,
      flex_settlement_summary: null,
      monthly_calculation_totals: zeroMonthlyCalculationTotals,
    })

    renderPage()

    expect(await screen.findByRole('button', { name: '提出する' })).toBeInTheDocument()
  })

  it('shows a submit control for an in-progress month with no attendance_months record yet', async () => {
    vi.spyOn(attendanceApi, 'fetchMonth').mockResolvedValue({
      days: [],
      month: null,
      flex_settlement_summary: null,
      monthly_calculation_totals: zeroMonthlyCalculationTotals,
    })

    renderPage()

    expect(await screen.findByRole('button', { name: '提出する' })).toBeInTheDocument()
  })

  it('disables the bulk-entry button once the month is submitted', async () => {
    vi.spyOn(attendanceApi, 'fetchMonth').mockResolvedValue({
      days: [],
      month: { ...notSubmittedMonth, status: 'submitted' },
      flex_settlement_summary: null,
      monthly_calculation_totals: zeroMonthlyCalculationTotals,
    })

    renderPage()

    await screen.findByText('提出済み')
    await waitFor(() => expect(screen.getByRole('button', { name: '一括入力' })).toBeDisabled())
  })

  it('keeps the bulk-entry button enabled for a not_submitted month', async () => {
    vi.spyOn(attendanceApi, 'fetchMonth').mockResolvedValue({
      days: [],
      month: notSubmittedMonth,
      flex_settlement_summary: null,
      monthly_calculation_totals: zeroMonthlyCalculationTotals,
    })
    vi.spyOn(usersApi, 'searchUsers').mockResolvedValue(paginatedApprover)

    renderPage()

    expect(await screen.findByRole('button', { name: '一括入力' })).not.toBeDisabled()
  })

  it('does not show a submit control for a future month', async () => {
    vi.spyOn(attendanceApi, 'fetchMonth').mockResolvedValue({
      days: [],
      month: null,
      flex_settlement_summary: null,
      monthly_calculation_totals: zeroMonthlyCalculationTotals,
    })

    renderPage('2026-08')

    await screen.findByText('2026年8月の勤怠')
    expect(screen.queryByRole('button', { name: '提出する' })).not.toBeInTheDocument()
  })

  it('does not show a submit control for an approved month', async () => {
    vi.spyOn(attendanceApi, 'fetchMonth').mockResolvedValue({
      days: [],
      month: { ...notSubmittedMonth, status: 'approved' },
      flex_settlement_summary: null,
      monthly_calculation_totals: zeroMonthlyCalculationTotals,
    })

    renderPage()

    await screen.findByText('2026年7月の勤怠')
    expect(screen.queryByRole('button', { name: '提出する' })).not.toBeInTheDocument()
  })

  it('opens a modal to pick the approver, mentions that submitting locks editing, and submits', async () => {
    vi.spyOn(attendanceApi, 'fetchMonth').mockResolvedValue({
      days: [],
      month: notSubmittedMonth,
      flex_settlement_summary: null,
      monthly_calculation_totals: zeroMonthlyCalculationTotals,
    })
    vi.spyOn(usersApi, 'searchUsers').mockResolvedValue(paginatedApprover)
    vi.spyOn(attendanceApi, 'submitMonth').mockResolvedValue({ ...notSubmittedMonth, status: 'submitted' })

    renderPage()

    await userEvent.click(await screen.findByRole('button', { name: '提出する' }))
    const dialog = await screen.findByRole('dialog')
    expect(within(dialog).getByText(/編集できなくなります/)).toBeInTheDocument()
    expect(within(dialog).getByText(/先に有給申請の承認を完了してください/)).toBeInTheDocument()

    await userEvent.click(within(dialog).getByRole('combobox'))
    await userEvent.type(await screen.findByPlaceholderText('氏名またはメールアドレスで検索'), '花子')
    await userEvent.click(await screen.findByRole('option', { name: '承認者花子(hanako@example.com)' }))
    await userEvent.click(within(dialog).getByRole('button', { name: '提出する' }))

    await waitFor(() => expect(attendanceApi.submitMonth).toHaveBeenCalledWith(yearMonth, 'approver-1'))
    await waitFor(() => expect(notify.success).toHaveBeenCalledWith('7月の勤怠を提出しました'))
  })

  it('disables the confirm button in the submit modal until an approver is picked', async () => {
    vi.spyOn(attendanceApi, 'fetchMonth').mockResolvedValue({
      days: [],
      month: notSubmittedMonth,
      flex_settlement_summary: null,
      monthly_calculation_totals: zeroMonthlyCalculationTotals,
    })
    vi.spyOn(usersApi, 'searchUsers').mockResolvedValue(paginatedApprover)

    renderPage()

    await userEvent.click(await screen.findByRole('button', { name: '提出する' }))
    const dialog = await screen.findByRole('dialog')

    expect(within(dialog).getByRole('button', { name: '提出する' })).toBeDisabled()
  })

  it('allows submitting without an approver when attendance_requires_approval is false', async () => {
    vi.spyOn(attendanceApi, 'fetchMonth').mockResolvedValue({
      days: [],
      month: notSubmittedMonth,
      flex_settlement_summary: null,
      monthly_calculation_totals: zeroMonthlyCalculationTotals,
    })
    vi.spyOn(usersApi, 'searchUsers').mockResolvedValue(paginatedApprover)
    vi.spyOn(attendanceApi, 'submitMonth').mockResolvedValue({ ...notSubmittedMonth, status: 'submitted' })

    renderPage(yearMonth, false)

    await userEvent.click(await screen.findByRole('button', { name: '提出する' }))
    const dialog = await screen.findByRole('dialog')
    expect(within(dialog).getByText(/現在の設定では承認者の指定は不要です/)).toBeInTheDocument()
    expect(within(dialog).getByRole('button', { name: '提出する' })).not.toBeDisabled()

    await userEvent.click(within(dialog).getByRole('button', { name: '提出する' }))

    await waitFor(() => expect(attendanceApi.submitMonth).toHaveBeenCalledWith(yearMonth, undefined))
  })

  it('shows legal holiday warning badges', async () => {
    vi.spyOn(attendanceApi, 'fetchMonth').mockResolvedValue({
      days: [],
      month: {
        ...notSubmittedMonth,
        legal_holiday_warnings: [
          { rule: 'weekly', period_start: '2026-07-01', period_end: '2026-07-31', legal_holiday_count: 2, required_count: 4 },
        ],
      },
      flex_settlement_summary: null,
      monthly_calculation_totals: zeroMonthlyCalculationTotals,
    })

    renderPage()

    expect(await screen.findByText(/法定休日不足/)).toBeInTheDocument()
  })

  it('shows compensatory leave warnings as warning badges with the backend message', async () => {
    const message = '2026-08-02 の休日出勤の実績が取り消されたため、既に使用した代休との整合性を確認してください。'
    vi.spyOn(attendanceApi, 'fetchMonth').mockResolvedValue({
      days: [],
      month: { ...notSubmittedMonth, compensatory_leave_warnings: [message] },
      flex_settlement_summary: null,
      monthly_calculation_totals: zeroMonthlyCalculationTotals,
    })

    renderPage()

    expect(await screen.findByText(message)).toBeInTheDocument()
  })

  it('does not show compensatory leave warnings when there are none', async () => {
    vi.spyOn(attendanceApi, 'fetchMonth').mockResolvedValue({
      days: [],
      month: notSubmittedMonth,
      flex_settlement_summary: null,
      monthly_calculation_totals: zeroMonthlyCalculationTotals,
    })

    renderPage()

    expect(await screen.findByRole('button', { name: '提出する' })).toBeInTheDocument()
    expect(screen.queryByText(/休日出勤の実績が取り消されたため/)).not.toBeInTheDocument()
  })

  it('shows the return comment for a returned month', async () => {
    vi.spyOn(attendanceApi, 'fetchMonth').mockResolvedValue({
      days: [],
      month: { ...notSubmittedMonth, status: 'returned', return_comment: '休憩時間の入力に不備があります' },
      flex_settlement_summary: null,
      monthly_calculation_totals: zeroMonthlyCalculationTotals,
    })
    vi.spyOn(usersApi, 'searchUsers').mockResolvedValue(paginatedApprover)

    renderPage()

    expect(await screen.findByText('差戻し理由: 休憩時間の入力に不備があります')).toBeInTheDocument()
  })

  it('says the origin was rejected and shows the previous rejection reason, not the return comment, when resubmitting a rejected month', async () => {
    vi.spyOn(attendanceApi, 'fetchMonth').mockResolvedValue({
      days: [],
      month: { ...notSubmittedMonth, status: 'returned', is_rejection: true, return_comment: '打刻漏れの説明が不足しています' },
      flex_settlement_summary: null,
      monthly_calculation_totals: zeroMonthlyCalculationTotals,
    })
    vi.spyOn(usersApi, 'searchUsers').mockResolvedValue(paginatedApprover)
    vi.spyOn(workflowRequestsApi, 'fetchWorkflowRequest').mockResolvedValue(originWorkflowRequest)

    renderPage(yearMonth, true, undefined, '?resubmissionOf=wf-1')

    expect(await screen.findByText('却下された申請を元にしています')).toBeInTheDocument()
    expect(screen.getByText('前回の却下理由')).toBeInTheDocument()
    expect(screen.getByText('却下理由: 打刻漏れの説明が不足しています')).toBeInTheDocument()
    expect(screen.queryByText(/差戻し理由/)).not.toBeInTheDocument()
  })

  it('shows 却下 for a rejected month from the month itself, even without resubmissionOf', async () => {
    vi.spyOn(attendanceApi, 'fetchMonth').mockResolvedValue({
      days: [],
      month: { ...notSubmittedMonth, status: 'returned', is_rejection: true, return_comment: '打刻漏れの説明が不足しています' },
      flex_settlement_summary: null,
      monthly_calculation_totals: zeroMonthlyCalculationTotals,
    })
    vi.spyOn(usersApi, 'searchUsers').mockResolvedValue(paginatedApprover)

    renderPage()

    expect(await screen.findByText('却下理由: 打刻漏れの説明が不足しています')).toBeInTheDocument()
    expect(screen.queryByText(/差戻し理由/)).not.toBeInTheDocument()
    expect(screen.getByText('却下')).toBeInTheDocument()
  })

  it('keeps the return comment and shows no rejection notice when the origin was returned', async () => {
    vi.spyOn(attendanceApi, 'fetchMonth').mockResolvedValue({
      days: [],
      month: { ...notSubmittedMonth, status: 'returned', return_comment: '休憩時間の入力に不備があります' },
      flex_settlement_summary: null,
      monthly_calculation_totals: zeroMonthlyCalculationTotals,
    })
    vi.spyOn(usersApi, 'searchUsers').mockResolvedValue(paginatedApprover)
    vi.spyOn(workflowRequestsApi, 'fetchWorkflowRequest').mockResolvedValue({
      ...originWorkflowRequest,
      status: 'returned',
      returned_at: '2026-08-02T00:00:00+09:00',
      rejected_at: null,
      rejection_reason: null,
    })

    renderPage(yearMonth, true, undefined, '?resubmissionOf=wf-1')

    expect(await screen.findByText('差戻し理由: 休憩時間の入力に不備があります')).toBeInTheDocument()
    expect(screen.queryByText('却下された申請を元にしています')).not.toBeInTheDocument()
  })

  it('does not show a return comment notice for a not_submitted month', async () => {
    vi.spyOn(attendanceApi, 'fetchMonth').mockResolvedValue({
      days: [],
      month: notSubmittedMonth,
      flex_settlement_summary: null,
      monthly_calculation_totals: zeroMonthlyCalculationTotals,
    })
    vi.spyOn(usersApi, 'searchUsers').mockResolvedValue(paginatedApprover)

    renderPage()

    await screen.findByText('2026年7月の勤怠')
    expect(screen.queryByText(/差戻し理由/)).not.toBeInTheDocument()
  })

  it('shows the revert reason for a not_submitted month that was reverted with a message', async () => {
    vi.spyOn(attendanceApi, 'fetchMonth').mockResolvedValue({
      days: [],
      month: { ...notSubmittedMonth, revert_comment: '日次の休憩入力に誤りがあります' },
      flex_settlement_summary: null,
      monthly_calculation_totals: zeroMonthlyCalculationTotals,
    })
    vi.spyOn(usersApi, 'searchUsers').mockResolvedValue(paginatedApprover)

    renderPage()

    expect(await screen.findByText('未提出に戻した理由: 日次の休憩入力に誤りがあります')).toBeInTheDocument()
  })

  it('does not show the revert reason when revert_comment is null', async () => {
    vi.spyOn(attendanceApi, 'fetchMonth').mockResolvedValue({
      days: [],
      month: notSubmittedMonth,
      flex_settlement_summary: null,
      monthly_calculation_totals: zeroMonthlyCalculationTotals,
    })
    vi.spyOn(usersApi, 'searchUsers').mockResolvedValue(paginatedApprover)

    renderPage()

    await screen.findByText('2026年7月の勤怠')
    expect(screen.queryByText(/未提出に戻した理由/)).not.toBeInTheDocument()
  })

  it('shows only the return comment, not the revert reason, for a returned month', async () => {
    vi.spyOn(attendanceApi, 'fetchMonth').mockResolvedValue({
      days: [],
      month: {
        ...notSubmittedMonth,
        status: 'returned',
        return_comment: '休憩時間の入力に不備があります',
        revert_comment: '日次の休憩入力に誤りがあります',
      },
      flex_settlement_summary: null,
      monthly_calculation_totals: zeroMonthlyCalculationTotals,
    })
    vi.spyOn(usersApi, 'searchUsers').mockResolvedValue(paginatedApprover)

    renderPage()

    expect(await screen.findByText('差戻し理由: 休憩時間の入力に不備があります')).toBeInTheDocument()
    expect(screen.queryByText(/未提出に戻した理由/)).not.toBeInTheDocument()
  })

  it('shows an error message when the fetch fails', async () => {
    vi.spyOn(attendanceApi, 'fetchMonth').mockRejectedValue(new Error('network down'))

    renderPage()

    expect(await screen.findByRole('alert')).toHaveTextContent('network down')
  })

  describe('勤怠確定取消依頼への導線', () => {
    const revertLinkName = '確定取消を依頼する'

    it('shows the guidance and a link to the request form for an approved month', async () => {
      vi.spyOn(attendanceApi, 'fetchMonth').mockResolvedValue({
        days: [],
        month: { ...notSubmittedMonth, status: 'approved' },
        flex_settlement_summary: null,
        monthly_calculation_totals: zeroMonthlyCalculationTotals,
      })

      renderPage()

      expect(await screen.findByText(/この月は承認済みのため編集できません/)).toBeInTheDocument()
      expect(screen.getByText(/（承認されると未提出に戻ります）/)).toBeInTheDocument()
      const link = screen.getByRole('link', { name: revertLinkName })
      const href = link.getAttribute('href') ?? ''
      expect(href).toContain('type=attendance_confirmation_revert')
      expect(href).toContain('target_year_month=2026-07')
    })

    it('does not show the guidance for a submitted or closed month', async () => {
      for (const status of ['submitted', 'closed'] as const) {
        vi.spyOn(attendanceApi, 'fetchMonth').mockResolvedValue({
          days: [],
          month: { ...notSubmittedMonth, status },
          flex_settlement_summary: null,
          monthly_calculation_totals: zeroMonthlyCalculationTotals,
        })

        const { unmount } = renderPage()

        await waitFor(() => expect(requestTypesApi.fetchRequestTypes).toHaveBeenCalled())
        await screen.findByText('2026年7月の勤怠')
        expect(screen.queryByRole('link', { name: revertLinkName })).not.toBeInTheDocument()
        expect(screen.queryByText(/この月は承認済みのため編集できません/)).not.toBeInTheDocument()
        unmount()
      }
    })

    it('does not show the guidance when the revert request type is not returned', async () => {
      vi.spyOn(attendanceApi, 'fetchMonth').mockResolvedValue({
        days: [],
        month: { ...notSubmittedMonth, status: 'approved' },
        flex_settlement_summary: null,
        monthly_calculation_totals: zeroMonthlyCalculationTotals,
      })
      vi.spyOn(requestTypesApi, 'fetchRequestTypes').mockResolvedValue([])

      renderPage()

      await waitFor(() => expect(requestTypesApi.fetchRequestTypes).toHaveBeenCalled())
      await screen.findByText('2026年7月の勤怠')
      expect(screen.queryByRole('link', { name: revertLinkName })).not.toBeInTheDocument()
      expect(screen.queryByText(/この月は承認済みのため編集できません/)).not.toBeInTheDocument()
    })

    it('does not show the guidance or fetch request types when workflow.requests is disabled', async () => {
      authState.user = { ...currentUser, effective_features: ['paid_leave.requests'] }
      vi.spyOn(attendanceApi, 'fetchMonth').mockResolvedValue({
        days: [],
        month: { ...notSubmittedMonth, status: 'approved' },
        flex_settlement_summary: null,
        monthly_calculation_totals: zeroMonthlyCalculationTotals,
      })

      renderPage()

      await screen.findByText('2026年7月の勤怠')
      expect(screen.queryByRole('link', { name: revertLinkName })).not.toBeInTheDocument()
      expect(screen.queryByText(/この月は承認済みのため編集できません/)).not.toBeInTheDocument()
      expect(requestTypesApi.fetchRequestTypes).not.toHaveBeenCalled()
    })
  })

  describe('back link', () => {
    const mockMonth = () =>
      vi.spyOn(attendanceApi, 'fetchMonth').mockImplementation((ym) =>
        Promise.resolve({ days: [], month: { ...notSubmittedMonth, year_month: ym }, flex_settlement_summary: null, monthly_calculation_totals: zeroMonthlyCalculationTotals }),
      )

    it('shows no back link when opened from the menu, and links to the months list instead', async () => {
      mockMonth()
      renderPage()
      await screen.findByText('2026年7月の勤怠')

      expect(screen.queryByRole('link', { name: /に戻る$/ })).not.toBeInTheDocument()
      expect(screen.getByRole('link', { name: '月の一覧' })).toHaveAttribute('href', '/attendance/months')
    })

    it('hides the 月の一覧 link while the back link to the list is shown', async () => {
      mockMonth()
      renderPage(yearMonth, true, { backTo: { pathname: '/attendance/months', search: '', hash: '' } })
      await screen.findByText('2026年7月の勤怠')

      expect(screen.getByRole('link', { name: '月次勤怠に戻る' })).toBeInTheDocument()
      expect(screen.queryByRole('link', { name: '月の一覧' })).not.toBeInTheDocument()
    })

    it('returns to the recorded list with its query and keeps it after moving to the previous month', async () => {
      mockMonth()
      renderPage(yearMonth, true, { backTo: { pathname: '/attendance/months', search: '?year=2026&page=2', hash: '' } })
      await screen.findByText('2026年7月の勤怠')

      expect(screen.getByRole('link', { name: '月次勤怠に戻る' })).toHaveAttribute('href', '/attendance/months?year=2026&page=2')

      await userEvent.click(screen.getByRole('button', { name: '前月' }))

      await waitFor(() => expect(screen.getByText('2026-06')).toBeInTheDocument())
      expect(screen.getByRole('link', { name: '月次勤怠に戻る' })).toHaveAttribute('href', '/attendance/months?year=2026&page=2')
    })
  })

  describe('month navigation', () => {
    it('allows navigation in the employment period regardless of work-style assignments', async () => {
      vi.spyOn(attendanceApi, 'fetchMonth').mockImplementation((ym) =>
        Promise.resolve({ days: [], month: { ...notSubmittedMonth, year_month: ym }, flex_settlement_summary: null, monthly_calculation_totals: zeroMonthlyCalculationTotals }),
      )
      renderPage()
      await screen.findByText('2026年7月の勤怠')

      expect(screen.getByRole('button', { name: '前月' })).not.toBeDisabled()
      expect(screen.getByRole('button', { name: '次月' })).toBeDisabled()
      expect(screen.queryByRole('link', { name: '一覧' })).not.toBeInTheDocument()
    })

    it('disables 次月 for the current month but allows navigating to earlier employment months', async () => {
      vi.spyOn(attendanceApi, 'fetchMonth').mockResolvedValue({
        days: [],
        month: notSubmittedMonth,
        flex_settlement_summary: null,
        monthly_calculation_totals: zeroMonthlyCalculationTotals,
      })
      renderPage()
      await screen.findByText('2026年7月の勤怠')

      expect(screen.getByRole('button', { name: '前月' })).not.toBeDisabled()
      expect(screen.getByRole('button', { name: '次月' })).toBeDisabled()
    })

    it('navigates to the previous employment month', async () => {
      vi.spyOn(attendanceApi, 'fetchMonth').mockImplementation((ym) =>
        Promise.resolve({ days: [], month: { ...notSubmittedMonth, year_month: ym }, flex_settlement_summary: null, monthly_calculation_totals: zeroMonthlyCalculationTotals }),
      )
      renderPage()
      await screen.findByText('2026年7月の勤怠')

      await userEvent.click(screen.getByRole('button', { name: '前月' }))

      expect(await screen.findByText('2026-06')).toBeInTheDocument()
    })
  })

  describe('422の項目エラー', () => {
    const SERVER_MESSAGE = 'サーバーの最初のエラー文'
    const HEADING = '入力内容を確認してください。'

    function unprocessable(keys: string[]) {
      return new ApiError(422, SERVER_MESSAGE, Object.fromEntries([...keys, 'unknown_key'].map((key) => [key, [`msg:${key}`]])))
    }

    async function openDialogAndSubmit(withApprover: boolean) {
      await userEvent.click(await screen.findByRole('button', { name: '提出する' }))
      const dialog = await screen.findByRole('dialog')
      if (withApprover) {
        await userEvent.click(within(dialog).getByRole('combobox'))
        await userEvent.type(await screen.findByPlaceholderText('氏名またはメールアドレスで検索'), '花子')
        await userEvent.click(await screen.findByRole('option', { name: '承認者花子(hanako@example.com)' }))
      }
      await userEvent.click(within(dialog).getByRole('button', { name: '提出する' }))
    }

    beforeEach(() => {
      vi.spyOn(attendanceApi, 'fetchMonth').mockResolvedValue({
        days: [],
        month: notSubmittedMonth,
        flex_settlement_summary: null,
        monthly_calculation_totals: zeroMonthlyCalculationTotals,
      })
      vi.spyOn(usersApi, 'searchUsers').mockResolvedValue(paginatedApprover)
    })

    it('shows the approver error once under the approver field when approval is required', async () => {
      vi.spyOn(attendanceApi, 'submitMonth').mockRejectedValue(unprocessable(['approver_user_id']))
      renderPage()

      await openDialogAndSubmit(true)

      await screen.findByText(HEADING)
      expect(screen.getAllByText('msg:approver_user_id')).toHaveLength(1)
      expect(screen.getAllByText('msg:unknown_key')).toHaveLength(1)
      expect(screen.queryByText(SERVER_MESSAGE)).not.toBeInTheDocument()
    })

    it('keeps the approver error in the summary when the approver field is not shown', async () => {
      vi.spyOn(attendanceApi, 'submitMonth').mockRejectedValue(unprocessable(['approver_user_id']))
      renderPage(yearMonth, false)

      await openDialogAndSubmit(false)

      await screen.findByText(HEADING)
      expect(screen.getAllByText('msg:approver_user_id')).toHaveLength(1)
      expect(screen.getAllByText('msg:unknown_key')).toHaveLength(1)
    })
  })
})
