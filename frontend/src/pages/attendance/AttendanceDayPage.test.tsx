import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, Route, Routes, useLocation } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import * as attendanceApi from '../../api/attendance'
import { ApiError } from '../../api/client'
import * as employeeShiftAssignmentsApi from '../../api/employeeShiftAssignments'
import * as compensatoryLeaveApi from '../../api/compensatoryLeave'
import * as paidLeaveApi from '../../api/paidLeave'
import * as shiftSwapApi from '../../api/shiftSwap'
import * as specialLeaveApi from '../../api/specialLeave'
import * as usersApi from '../../api/users'
import { notify } from '../../lib/notify'
import type {
  AttendanceDay,
  AttendanceDayLeave,
  AttendanceMonth,
  AttendanceMonthlyCalculationTotals,
  AttendancePunch,
  CompensatoryLeaveRequest,
  PaidLeaveRequest,
  Paginated,
  ShiftSwapRequest,
  User,
} from '../../api/types'
import { AppSettingsContext } from '../../contexts/AppSettingsContext'
import { pickDate, pickDateTime } from '../../test-support/pickerInteractions'
import { AttendanceDayPage } from './AttendanceDayPage'
import { formatDate } from '../../utils/weekDates'

const date = '2026-07-06'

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

const notSubmittedMonth: AttendanceMonth = {
  workflow_request_id: null,
  id: 'month-1',
  user_id: 'user-1',
  year_month: date.slice(0, 7),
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

const currentUser: User = {
  id: 'user-1',
  name: '本人太郎',
  email: 'taro@example.com',
  department: null,
  job_title: null,
  employment_status: 'active',
  last_login_at: null,
}

vi.mock('../../lib/notify', () => ({ notify: { success: vi.fn() } }))

vi.mock('../../auth/useAuth', () => ({
  useAuth: () => ({ user: currentUser }),
}))

const recordedDay: AttendanceDay = {
  id: 'day-1',
  user_id: 'user-1',
  work_date: date,
  status: 'clocked_out',
  actual_start_at: `${date}T09:00:00+09:00`,
  actual_end_at: `${date}T18:00:00+09:00`,
  utc_offset_minutes: 540,
  work_type: null,
  note: null,
  is_locked: false,
  breaks: [{ id: 1, break_start_at: `${date}T12:00:00+09:00`, break_end_at: `${date}T12:45:00+09:00` }],
  calculation: {
    planned_work_minutes: 480,
    work_minutes: 480,
    prescribed_work_minutes: 480,
    statutory_within_overtime_minutes: 0,
    statutory_excess_overtime_minutes: 0,
    late_night_work_minutes: 0,
    late_night_prescribed_work_minutes: 0,
    late_night_statutory_within_overtime_minutes: 0,
    late_night_statutory_excess_overtime_minutes: 0,
    legal_holiday_work_minutes: 0,
    prescribed_holiday_work_minutes: 0,
    late_night_legal_holiday_work_minutes: 0,
    late_night_prescribed_holiday_work_minutes: 0,
    has_core_time_violation: false,
    is_manually_adjusted: false,
  },
}

function LocationProbe() {
  const location = useLocation()
  return (
    <>
      <div data-testid="location">{location.pathname + location.search}</div>
      <div data-testid="location-state">{JSON.stringify(location.state ?? null)}</div>
    </>
  )
}

/** leaveRequiresApproval: 有給・特別休暇・代休の承認の設定(既定は承認不要=承認済みの休暇は直接取り消す)。 */
function renderPage(
  days: AttendanceDay[] = [recordedDay],
  routeDate = date,
  shiftSwapRequiresApproval = true,
  initialState?: unknown,
  leaveRequiresApproval = false,
) {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  vi.spyOn(attendanceApi, 'fetchWeek').mockResolvedValue(days)
  vi.spyOn(employeeShiftAssignmentsApi, 'fetchShiftAssignments').mockResolvedValue([])

  return render(
    <QueryClientProvider client={queryClient}>
      <AppSettingsContext.Provider
        value={{
          systemSettings: {
            paid_leave_requires_approval: leaveRequiresApproval,
            special_leave_requires_approval: leaveRequiresApproval,
            shift_swap_requires_approval: shiftSwapRequiresApproval,
            attendance_requires_approval: true,
            expense_claim_requires_approval: true,
            compensatory_leave_requires_approval: leaveRequiresApproval,
            default_timezone: 'Asia/Tokyo',
            default_work_style_id: null,
            default_work_style: null,
            attendance_submission_deadline_day: 5,
            attendance_month_close_deadline_day: 10,
          },
          isLoading: false,
        }}
      >
        <MemoryRouter initialEntries={[{ pathname: `/attendance/days/${routeDate}`, state: initialState }]}>
          <Routes>
            <Route path="/attendance/days/:date" element={<AttendanceDayPage />} />
            <Route path="/attendance/week" element={<LocationProbe />} />
          </Routes>
        </MemoryRouter>
      </AppSettingsContext.Provider>
    </QueryClientProvider>,
  )
}

describe('AttendanceDayPage', () => {
  beforeEach(() => {
    vi.restoreAllMocks()
    vi.spyOn(attendanceApi, 'fetchMonth').mockResolvedValue({
      days: [],
      month: notSubmittedMonth,
      flex_settlement_summary: null,
      monthly_calculation_totals: zeroMonthlyCalculationTotals,
    })
  })

  it('shows the recorded day summary and status', async () => {
    vi.spyOn(attendanceApi, 'fetchPunches').mockResolvedValue([])
    renderPage([recordedDay])

    expect(await screen.findByText('7月6日の勤怠')).toBeInTheDocument()
    expect(screen.getByText(`${date}(月)`)).toBeInTheDocument()
    expect(screen.getByRole('heading', { name: '日別の内訳' })).toBeInTheDocument()
    expect(screen.getByText('退勤済み')).toBeInTheDocument()
    expect(screen.getByText('09:00')).toBeInTheDocument()
    expect(screen.getByText('18:00')).toBeInTheDocument()
  })

  it('links to the previous day, the next day, and the containing week', async () => {
    vi.spyOn(attendanceApi, 'fetchPunches').mockResolvedValue([])
    renderPage([recordedDay])

    await screen.findByText('7月6日の勤怠')

    expect(screen.getByRole('link', { name: '前日' })).toHaveAttribute('href', '/attendance/days/2026-07-05')
    expect(screen.getByRole('link', { name: '翌日' })).toHaveAttribute('href', '/attendance/days/2026-07-07')
    expect(screen.getByRole('link', { name: '週次' })).toHaveAttribute('href', `/attendance/week?start=${date}`)
    expect(screen.getByRole('link', { name: '今日' })).toHaveAttribute('href', `/attendance/days/${formatDate(new Date())}`)
  })

  it('disables 今日 when displaying today', async () => {
    const today = formatDate(new Date())
    renderPage([], today)

    const [, month, day] = today.split('-').map(Number)
    await screen.findByText(`${month}月${day}日の勤怠`)
    expect(screen.getByRole('button', { name: '今日' })).toBeDisabled()
  })

  it('edits the day and saves it as a decomposed daily edit', async () => {
    vi.spyOn(attendanceApi, 'fetchPunches').mockResolvedValue([])
    vi.spyOn(attendanceApi, 'updateAttendanceDay').mockResolvedValue({ ...recordedDay, note: '修正済み' })
    renderPage([recordedDay])

    await userEvent.click(await screen.findByRole('button', { name: '編集' }))
    await userEvent.type(screen.getByLabelText('修正理由'), '打刻ミスの修正')
    await userEvent.click(screen.getByRole('button', { name: '保存' }))

    await waitFor(() =>
      expect(attendanceApi.updateAttendanceDay).toHaveBeenCalledWith('day-1', expect.objectContaining({ reason: '打刻ミスの修正' })),
    )
  })

  it('returns to the recorded origin after deleting the day', async () => {
    vi.spyOn(attendanceApi, 'fetchPunches').mockResolvedValue([])
    vi.spyOn(attendanceApi, 'deleteAttendanceDay').mockResolvedValue({ deleted: true })
    renderPage([recordedDay], date, true, { backTo: { pathname: '/attendance/week', search: '?start=2026-07-06', hash: '' } })

    await userEvent.click(await screen.findByRole('button', { name: '削除' }))
    await userEvent.type(screen.getByLabelText('削除理由'), '二重入力の削除')
    await userEvent.selectOptions(screen.getByLabelText('打刻ログの扱い'), 'delete_punches')
    await userEvent.click(screen.getByRole('button', { name: '削除する' }))

    expect(await screen.findByTestId('location')).toHaveTextContent('/attendance/week?start=2026-07-06')
  })

  it('shows no back link when opened from the menu (no origin)', async () => {
    renderPage([recordedDay])

    await screen.findByText('7月6日の勤怠')
    expect(screen.queryByRole('link', { name: /に戻る$/ })).not.toBeInTheDocument()
  })

  it('shows a back link to the week when drilled down from the week page', async () => {
    renderPage([recordedDay], date, true, { backTo: { pathname: '/attendance/week', search: '?start=2026-07-06', hash: '' } })

    expect(await screen.findByRole('link', { name: '週次勤怠に戻る' })).toHaveAttribute('href', '/attendance/week?start=2026-07-06')
  })

  it('opens the week page from the 週次 link without the origin state', async () => {
    renderPage([recordedDay], date, true, { backTo: { pathname: '/attendance/week', search: '?start=2026-07-06', hash: '' } })

    await userEvent.click(await screen.findByRole('link', { name: '週次' }))

    expect(await screen.findByTestId('location')).toHaveTextContent('/attendance/week?start=2026-07-06')
    expect(screen.getByTestId('location-state')).toHaveTextContent('null')
  })

  it('deletes the day after confirming with a reason (UC-A015)', async () => {
    vi.spyOn(attendanceApi, 'fetchPunches').mockResolvedValue([])
    vi.spyOn(attendanceApi, 'deleteAttendanceDay').mockResolvedValue({ deleted: true })
    renderPage([recordedDay])

    await userEvent.click(await screen.findByRole('button', { name: '削除' }))
    await userEvent.type(screen.getByLabelText('削除理由'), '二重入力の削除')
    await userEvent.selectOptions(screen.getByLabelText('打刻ログの扱い'), 'delete_punches')
    await userEvent.click(screen.getByRole('button', { name: '削除する' }))

    await waitFor(() =>
      expect(attendanceApi.deleteAttendanceDay).toHaveBeenCalledWith('day-1', {
        reason: '二重入力の削除',
        punch_log_action: 'delete_punches',
      }),
    )
  })

  it('shows the input source of each punch as a badge (AI連携・Web)', async () => {
    const basePunch: AttendancePunch = {
      id: 'punch-20',
      user_id: 'user-1',
      work_date: date,
      punch_type: 'clock_in',
      punched_at: `${date}T09:30:00+09:00`,
      source: 'integration:mcp_client',
      is_time_specified: null,
      note: null,
      status: 'active',
      correction_reason: null,
      corrected_by_user_id: null,
      corrected_at: null,
      superseded_by_punch_id: null,
      created_at: null,
    }
    vi.spyOn(attendanceApi, 'fetchPunches').mockResolvedValue([
      basePunch,
      { ...basePunch, id: 'punch-21', punch_type: 'clock_out', punched_at: `${date}T18:00:00+09:00`, source: 'web' },
    ])
    renderPage([recordedDay])

    expect(await screen.findByText('AI連携')).toBeInTheDocument()
    expect(screen.getByText('Web')).toBeInTheDocument()
  })

  it('shows the 時刻指定 badge only on punches recorded with a specified time', async () => {
    const basePunch: AttendancePunch = {
      id: 'punch-50',
      user_id: 'user-1',
      work_date: date,
      punch_type: 'clock_in',
      punched_at: `${date}T09:00:00+09:00`,
      source: 'web',
      is_time_specified: false,
      note: null,
      status: 'active',
      correction_reason: null,
      corrected_by_user_id: null,
      corrected_at: null,
      superseded_by_punch_id: null,
      created_at: null,
    }
    vi.spyOn(attendanceApi, 'fetchPunches').mockResolvedValue([
      basePunch,
      { ...basePunch, id: 'punch-51', punch_type: 'break_start', punched_at: `${date}T12:00:00+09:00`, is_time_specified: true },
      { ...basePunch, id: 'punch-52', punch_type: 'break_end', punched_at: `${date}T13:00:00+09:00`, is_time_specified: null },
    ])
    renderPage([recordedDay])

    expect(await screen.findByText('時刻指定')).toBeInTheDocument()
    expect(screen.getAllByText('時刻指定')).toHaveLength(1)
    expect(within(screen.getByText('時刻指定').closest('li')!).getByText('休憩開始')).toBeInTheDocument()
  })

  it('shows 時刻指定 next to 訂正済み for a corrected punch recorded with a specified time', async () => {
    const correctedPunch: AttendancePunch = {
      id: 'punch-60',
      user_id: 'user-1',
      work_date: date,
      punch_type: 'clock_in',
      punched_at: `${date}T09:30:00+09:00`,
      source: 'web',
      is_time_specified: true,
      note: null,
      status: 'corrected',
      correction_reason: '打刻時刻の入力ミス',
      corrected_by_user_id: 'user-1',
      corrected_at: `${date}T10:00:00+09:00`,
      superseded_by_punch_id: 'punch-61',
      created_at: null,
    }
    vi.spyOn(attendanceApi, 'fetchPunches').mockResolvedValue([correctedPunch])
    renderPage([recordedDay])

    await userEvent.click(await screen.findByRole('button', { name: 'ログを編集' }))

    const row = screen.getByText('訂正済み').closest('li')!
    expect(within(row).getByText('時刻指定')).toBeInTheDocument()
  })

  it('explains that a punch entered with a time is recorded as 時刻指定 in the add form and the correction form', async () => {
    const punch: AttendancePunch = {
      id: 'punch-70',
      user_id: 'user-1',
      work_date: date,
      punch_type: 'clock_in',
      punched_at: `${date}T09:30:00+09:00`,
      source: 'web',
      is_time_specified: false,
      note: null,
      status: 'active',
      correction_reason: null,
      corrected_by_user_id: null,
      corrected_at: null,
      superseded_by_punch_id: null,
      created_at: null,
    }
    const explanation = '時刻を入力した打刻は『時刻指定』として記録されます。'
    vi.spyOn(attendanceApi, 'fetchPunches').mockResolvedValue([punch])
    renderPage([recordedDay])

    await userEvent.click(await screen.findByRole('button', { name: 'ログを編集' }))
    expect(screen.getByText(explanation)).toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: '訂正' }))
    expect(screen.getAllByText(explanation)).toHaveLength(2)
  })

  it('shows the punch log and corrects an active punch (UC-A013)', async () => {
    const punch: AttendancePunch = {
      id: 'punch-10',
      user_id: 'user-1',
      work_date: date,
      punch_type: 'clock_in',
      punched_at: `${date}T09:30:00+09:00`,
      source: 'web',
      is_time_specified: null,
      note: null,
      status: 'active',
      correction_reason: null,
      corrected_by_user_id: null,
      corrected_at: null,
      superseded_by_punch_id: null,
      created_at: null,
    }
    vi.spyOn(attendanceApi, 'fetchPunches').mockResolvedValue([punch])
    vi.spyOn(attendanceApi, 'correctPunch').mockResolvedValue({ ...punch, id: 'punch-11', status: 'active' })
    renderPage([recordedDay])

    expect(await screen.findByText('有効')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: '訂正' })).not.toBeInTheDocument()
    expect(screen.getAllByRole('button', { name: '削除' })).toHaveLength(1)

    await userEvent.click(screen.getByRole('button', { name: 'ログを編集' }))
    await userEvent.click(screen.getByRole('button', { name: '訂正' }))
    await userEvent.type(screen.getByLabelText('訂正理由'), '打刻時刻の入力ミス')
    await userEvent.click(screen.getByRole('button', { name: '訂正を保存' }))

    await waitFor(() =>
      expect(attendanceApi.correctPunch).toHaveBeenCalledWith('punch-10', expect.objectContaining({ reason: '打刻時刻の入力ミス' })),
    )
  })

  it('adds a punch from the punch log edit mode', async () => {
    vi.spyOn(attendanceApi, 'fetchPunches').mockResolvedValue([])
    vi.spyOn(attendanceApi, 'createPunch').mockResolvedValue({
      id: 'punch-10',
      user_id: 'user-1',
      work_date: date,
      punch_type: 'clock_in',
      punched_at: `${date}T09:00:00+09:00`,
      source: 'web',
      is_time_specified: null,
      note: null,
      status: 'active',
      correction_reason: null,
      corrected_by_user_id: null,
      corrected_at: null,
      superseded_by_punch_id: null,
      created_at: null,
    })
    renderPage([recordedDay])

    await userEvent.click(await screen.findByRole('button', { name: 'ログを編集' }))
    await userEvent.selectOptions(screen.getByLabelText('追加する打刻種別'), 'clock_out')
    await pickDateTime(userEvent.setup(), '追加する日時(日付)', '追加する日時(時刻)', `${date}T18:00`)
    await userEvent.clear(screen.getByLabelText('追加するオフセット'))
    await userEvent.type(screen.getByLabelText('追加するオフセット'), '+09:00')
    await userEvent.click(screen.getByRole('button', { name: '打刻を追加' }))

    await waitFor(() =>
      expect(attendanceApi.createPunch).toHaveBeenCalledWith({
        work_date: date,
        punch_type: 'clock_out',
        punched_at: `${date}T18:00:00+09:00`,
      }),
    )
  })

  it('shows only active punches by default and marks a corrected replacement as edited', async () => {
    const originalPunch: AttendancePunch = {
      id: 'punch-10',
      user_id: 'user-1',
      work_date: date,
      punch_type: 'clock_in',
      punched_at: `${date}T09:30:00+09:00`,
      source: 'web',
      is_time_specified: null,
      note: null,
      status: 'corrected',
      correction_reason: '打刻時刻の入力ミス',
      corrected_by_user_id: 'user-1',
      corrected_at: `${date}T10:00:00+09:00`,
      superseded_by_punch_id: 'punch-11',
      created_at: null,
    }
    const correctedPunch: AttendancePunch = {
      ...originalPunch,
      id: 'punch-11',
      punched_at: `${date}T09:00:00+09:00`,
      status: 'active',
      correction_reason: null,
      corrected_by_user_id: null,
      corrected_at: null,
      superseded_by_punch_id: null,
    }
    vi.spyOn(attendanceApi, 'fetchPunches').mockResolvedValue([originalPunch, correctedPunch])
    renderPage([recordedDay])

    expect(await screen.findByText('(編集済)')).toBeInTheDocument()
    expect(screen.queryByText('訂正済み')).not.toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: 'ログを編集' }))

    expect(screen.getByText('訂正済み')).toBeInTheDocument()
    expect(screen.getByText('理由: 打刻時刻の入力ミス')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: '閲覧に戻る' })).toBeInTheDocument()
  })

  it('cancels an in-progress punch correction when returning to view mode', async () => {
    const punch: AttendancePunch = {
      id: 'punch-10',
      user_id: 'user-1',
      work_date: date,
      punch_type: 'clock_in',
      punched_at: `${date}T09:30:00+09:00`,
      source: 'web',
      is_time_specified: null,
      note: null,
      status: 'active',
      correction_reason: null,
      corrected_by_user_id: null,
      corrected_at: null,
      superseded_by_punch_id: null,
      created_at: null,
    }
    vi.spyOn(attendanceApi, 'fetchPunches').mockResolvedValue([punch])
    renderPage([recordedDay])

    await userEvent.click(await screen.findByRole('button', { name: 'ログを編集' }))
    await userEvent.click(screen.getByRole('button', { name: '訂正' }))
    await userEvent.type(screen.getByLabelText('訂正理由'), '保存しない入力')

    await userEvent.click(screen.getByRole('button', { name: '閲覧に戻る' }))

    expect(screen.queryByLabelText('訂正理由')).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: '訂正を保存' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: '訂正' })).not.toBeInTheDocument()
  })

  it('shows a create form and creates a day when there is no record yet (UC-A016)', async () => {
    vi.spyOn(attendanceApi, 'fetchPunches').mockResolvedValue([])
    vi.spyOn(attendanceApi, 'createAttendanceDay').mockResolvedValue({ ...recordedDay, id: 'day-2' })
    vi.spyOn(attendanceApi, 'fetchAttendanceDayDefaults').mockResolvedValue({
      source: 'none',
      actual_start_at: null,
      actual_end_at: null,
      breaks: [],
    })
    renderPage([])

    expect(await screen.findByText('この日の勤怠記録はまだありません。実績を入力して作成できます。')).toBeInTheDocument()

    await userEvent.type(screen.getByLabelText('作成理由'), '実績の入力漏れ')
    await userEvent.click(screen.getByRole('button', { name: '作成' }))

    await waitFor(() =>
      expect(attendanceApi.createAttendanceDay).toHaveBeenCalledWith(
        expect.objectContaining({ user_id: 'user-1', work_date: date, reason: '実績の入力漏れ' }),
      ),
    )
  })

  it('reflects the schedule (including its break) as initial values when there is no record yet', async () => {
    vi.spyOn(attendanceApi, 'fetchPunches').mockResolvedValue([])
    vi.spyOn(attendanceApi, 'fetchAttendanceDayDefaults').mockResolvedValue({
      source: 'schedule',
      actual_start_at: `${date}T09:00:00+09:00`,
      actual_end_at: `${date}T18:00:00+09:00`,
      breaks: [{ start: `${date}T12:00:00+09:00`, end: `${date}T13:00:00+09:00` }],
    })
    renderPage([])

    expect(await screen.findByText('勤務予定(休憩を含む)を初期値として反映しました。')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: '出勤(日付)' })).toHaveTextContent(`${date}`)
    expect(screen.getByRole('button', { name: '出勤(時刻)' })).toHaveTextContent('09:00')
    expect(screen.getByRole('button', { name: '退勤(日付)' })).toHaveTextContent(`${date}`)
    expect(screen.getByRole('button', { name: '退勤(時刻)' })).toHaveTextContent('18:00')
    expect(screen.getByRole('button', { name: '休憩開始(日付)' })).toHaveTextContent(`${date}`)
    expect(screen.getByRole('button', { name: '休憩開始(時刻)' })).toHaveTextContent('12:00')
    expect(screen.getByRole('button', { name: '休憩終了(日付)' })).toHaveTextContent(`${date}`)
    expect(screen.getByRole('button', { name: '休憩終了(時刻)' })).toHaveTextContent('13:00')
  })

  it('replaces the create-form defaults when navigating to another day in the same week', async () => {
    const initialDate = '2026-07-25'
    const nextDate = '2026-07-26'
    vi.spyOn(attendanceApi, 'fetchPunches').mockResolvedValue([])
    vi.spyOn(attendanceApi, 'fetchAttendanceDayDefaults').mockImplementation(async (_userId, workDate) => ({
      source: 'system_default',
      actual_start_at: `${workDate}T${workDate === initialDate ? '09:00' : '10:00'}:00+09:00`,
      actual_end_at: `${workDate}T${workDate === initialDate ? '18:00' : '19:00'}:00+09:00`,
      breaks: [],
    }))
    renderPage([], initialDate)

    await waitFor(() => {
      expect(screen.getByRole('button', { name: '出勤(日付)' })).toHaveTextContent(initialDate)
      expect(screen.getByRole('button', { name: '出勤(時刻)' })).toHaveTextContent('09:00')
    })

    await userEvent.click(screen.getByRole('link', { name: '翌日' }))

    expect(await screen.findByText(`${nextDate}(日)`)).toBeInTheDocument()
    await waitFor(() => {
      expect(screen.getByRole('button', { name: '出勤(日付)' })).toHaveTextContent(nextDate)
      expect(screen.getByRole('button', { name: '出勤(時刻)' })).toHaveTextContent('10:00')
    })
    expect(attendanceApi.fetchAttendanceDayDefaults).toHaveBeenLastCalledWith('user-1', nextDate)
  })

  it('warns of insufficient break time before saving, without blocking the save (labor law article 34)', async () => {
    vi.spyOn(attendanceApi, 'fetchPunches').mockResolvedValue([])
    vi.spyOn(attendanceApi, 'createAttendanceDay').mockResolvedValue({ ...recordedDay, id: 'day-2' })
    vi.spyOn(attendanceApi, 'fetchAttendanceDayDefaults').mockResolvedValue({
      source: 'none',
      actual_start_at: null,
      actual_end_at: null,
      breaks: [],
    })
    renderPage([])

    await screen.findByText('この日の勤怠記録はまだありません。実績を入力して作成できます。')
    await pickDateTime(userEvent.setup(), '出勤(日付)', '出勤(時刻)', `${date}T09:00`)
    await pickDateTime(userEvent.setup(), '退勤(日付)', '退勤(時刻)', `${date}T18:00`)

    expect(await screen.findByText(/休憩が60分未満です/)).toBeInTheDocument()

    await userEvent.type(screen.getByLabelText('作成理由'), '休憩なしで退勤した')
    expect(screen.getByRole('button', { name: '作成' })).not.toBeDisabled()
  })

  it('adjusts the calculated breakdown after registering, without touching the raw punch data (manual override)', async () => {
    vi.spyOn(attendanceApi, 'fetchPunches').mockResolvedValue([])
    vi.spyOn(attendanceApi, 'adjustAttendanceDailyCalculation').mockResolvedValue({
      ...recordedDay,
      calculation: { ...recordedDay.calculation!, statutory_within_overtime_minutes: 30, is_manually_adjusted: true },
    })
    renderPage([recordedDay])

    await userEvent.click(await screen.findByRole('button', { name: '集計値を修正' }))
    const overtimeInput = screen.getByLabelText('法定内残業時間(分)')
    await userEvent.clear(overtimeInput)
    await userEvent.type(overtimeInput, '30')
    await userEvent.type(screen.getByLabelText('補正理由'), '休憩の取り方を考慮して補正')
    await userEvent.click(screen.getByRole('button', { name: '補正を保存' }))

    await waitFor(() =>
      expect(attendanceApi.adjustAttendanceDailyCalculation).toHaveBeenCalledWith(
        'day-1',
        expect.objectContaining({ statutory_within_overtime_minutes: 30, reason: '休憩の取り方を考慮して補正' }),
      ),
    )
  })

  it('adjusts the payroll work minutes (deemed-time override) alongside the calculated breakdown', async () => {
    vi.spyOn(attendanceApi, 'fetchPunches').mockResolvedValue([])
    vi.spyOn(attendanceApi, 'adjustAttendanceDailyCalculation').mockResolvedValue({
      ...recordedDay,
      calculation: { ...recordedDay.calculation!, payroll_work_minutes: 540, is_manually_adjusted: true },
    })
    renderPage([recordedDay])

    await userEvent.click(await screen.findByRole('button', { name: '集計値を修正' }))
    const payrollInput = screen.getByLabelText('給与計算上の労働時間(分)(みなし時間等)')
    await userEvent.clear(payrollInput)
    await userEvent.type(payrollInput, '540')
    await userEvent.type(screen.getByLabelText('補正理由'), 'みなし時間の個別補正')
    await userEvent.click(screen.getByRole('button', { name: '補正を保存' }))

    await waitFor(() =>
      expect(attendanceApi.adjustAttendanceDailyCalculation).toHaveBeenCalledWith(
        'day-1',
        expect.objectContaining({ payroll_work_minutes: 540, reason: 'みなし時間の個別補正' }),
      ),
    )
  })

  it('shows leave segments and their aggregated minutes on the summary', async () => {
    vi.spyOn(attendanceApi, 'fetchPunches').mockResolvedValue([])
    renderPage([
      {
        ...recordedDay,
        leave_segments: [
          { id: 1, start_at: `${date}T09:00:00+09:00`, end_at: `${date}T11:00:00+09:00`, note: '寝坊のため' },
        ],
        calculation: { ...recordedDay.calculation!, absence_minutes: 120, special_leave_days: 1 },
      },
    ])

    expect(await screen.findByText(/遅刻・早退 09:00 〜 11:00 \(寝坊のため\)/)).toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: '詳しく表示' }))
    expect(screen.getByText('欠勤時間')).toBeInTheDocument()
    expect(screen.getByText('欠勤日数').nextElementSibling).toHaveTextContent('0日')
    expect(screen.getByText('特別休暇日数').nextElementSibling).toHaveTextContent('1日')
    expect(screen.getByText('欠勤あり')).toBeInTheDocument()
  })

  it('adds an absence segment on the create form and submits it (UC-A016)', async () => {
    vi.spyOn(attendanceApi, 'fetchPunches').mockResolvedValue([])
    vi.spyOn(attendanceApi, 'createAttendanceDay').mockResolvedValue({ ...recordedDay, id: 'day-2' })
    vi.spyOn(attendanceApi, 'fetchAttendanceDayDefaults').mockResolvedValue({
      source: 'none',
      actual_start_at: null,
      actual_end_at: null,
      breaks: [],
    })
    renderPage([])

    await screen.findByText('この日の勤怠記録はまだありません。実績を入力して作成できます。')
    await userEvent.click(screen.getByRole('button', { name: '遅刻・早退を追加' }))
    await pickDateTime(userEvent.setup(), '遅刻・早退開始(日付)', '遅刻・早退開始(時刻)', `${date}T09:00`)
    await pickDateTime(userEvent.setup(), '遅刻・早退終了(日付)', '遅刻・早退終了(時刻)', `${date}T11:00`)
    await userEvent.type(screen.getByLabelText('作成理由'), '午前は欠勤')
    await userEvent.click(screen.getByRole('button', { name: '作成' }))

    await waitFor(() =>
      expect(attendanceApi.createAttendanceDay).toHaveBeenCalledWith(
        expect.objectContaining({
          leave_segments: [expect.objectContaining({ start: expect.any(String), end: expect.any(String) })],
        }),
      ),
    )
  })

  it('shows the eight calculation adjustment inputs', async () => {
    vi.spyOn(attendanceApi, 'fetchPunches').mockResolvedValue([])
    renderPage([recordedDay])

    await userEvent.click(await screen.findByRole('button', { name: '集計値を修正' }))
    expect(screen.getByLabelText('所定労働時間(分)')).toBeInTheDocument()
    expect(screen.getByLabelText('法定内残業時間(分)')).toBeInTheDocument()
    expect(screen.getByLabelText('法定外残業時間(分)')).toBeInTheDocument()
    expect(screen.getByLabelText('法定休日労働時間(分)')).toBeInTheDocument()
    expect(screen.getByLabelText('給与計算上の労働時間(分)(みなし時間等)')).toBeInTheDocument()
    expect(screen.getByLabelText('うち深夜所定労働時間(分)')).toBeInTheDocument()
    expect(screen.getByLabelText('うち深夜法定内残業時間(分)')).toBeInTheDocument()
    expect(screen.getByLabelText('うち深夜法定外残業時間(分)')).toBeInTheDocument()
    expect(screen.getByLabelText('うち深夜法定休日労働時間(分)')).toBeInTheDocument()
  })

  it('hides edit/delete/adjust/punch-log-edit controls and shows a notice once the month is submitted', async () => {
    vi.spyOn(attendanceApi, 'fetchPunches').mockResolvedValue([])
    vi.spyOn(attendanceApi, 'fetchMonth').mockResolvedValue({
      days: [],
      month: { ...notSubmittedMonth, status: 'submitted' },
      flex_settlement_summary: null,
      monthly_calculation_totals: zeroMonthlyCalculationTotals,
    })
    renderPage([recordedDay])

    expect(await screen.findByText('7月6日の勤怠')).toBeInTheDocument()
    expect(await screen.findAllByText(/提出済みのため、この日は編集できません/)).not.toHaveLength(0)
    expect(screen.queryByRole('button', { name: '編集' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: '削除' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: '集計値を修正' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'ログを編集' })).not.toBeInTheDocument()
  })

  it('hides the create form and shows a notice for a missing day once the month is submitted', async () => {
    vi.spyOn(attendanceApi, 'fetchPunches').mockResolvedValue([])
    vi.spyOn(attendanceApi, 'fetchMonth').mockResolvedValue({
      days: [],
      month: { ...notSubmittedMonth, status: 'submitted' },
      flex_settlement_summary: null,
      monthly_calculation_totals: zeroMonthlyCalculationTotals,
    })
    renderPage([])

    expect(await screen.findByText('7月6日の勤怠')).toBeInTheDocument()
    expect(screen.queryByText('この日の勤怠記録はまだありません。実績を入力して作成できます。')).not.toBeInTheDocument()
    expect(await screen.findAllByText(/提出済みのため、この日は編集できません/)).not.toHaveLength(0)
  })

  it('locks a day whose own is_locked flag is true even if the month projection has not caught up', async () => {
    vi.spyOn(attendanceApi, 'fetchPunches').mockResolvedValue([])
    renderPage([{ ...recordedDay, is_locked: true }])

    expect(await screen.findByText('7月6日の勤怠')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: '編集' })).not.toBeInTheDocument()
  })

  it('shows an error message when the week fails to load', async () => {
    vi.spyOn(attendanceApi, 'fetchWeek').mockRejectedValue(new Error('network down'))
    vi.spyOn(attendanceApi, 'fetchPunches').mockResolvedValue([])
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })

    render(
      <QueryClientProvider client={queryClient}>
        <MemoryRouter initialEntries={[`/attendance/days/${date}`]}>
          <Routes>
            <Route path="/attendance/days/:date" element={<AttendanceDayPage />} />
          </Routes>
        </MemoryRouter>
      </QueryClientProvider>,
    )

    expect(await screen.findByRole('alert')).toHaveTextContent('network down')
  })

  describe('振替休日申請', () => {
    const holidayDay: AttendanceDay = { ...recordedDay, day_classification: 'legal_holiday' }
    const approver: User = {
      id: 'approver-1',
      name: '承認者花子',
      email: 'hanako@example.com',
      department: null,
      job_title: null,
      employment_status: 'active',
      last_login_at: null,
    }
    const approverSearchResult: Paginated<User> = {
      data: [approver],
      meta: { current_page: 1, last_page: 1, total: 1 },
      links: { next: null, prev: null },
    }
    const createdRequest: ShiftSwapRequest = {
      workflow_request_id: null,
      id: 'shift-swap-1',
      user_id: 'user-1',
      status: 'submitted',
      target_date: date,
      substitute_date: '2026-07-13',
      reason: null,
      return_comment: null,
      submitted_at: '2026-07-06T00:00:00+09:00',
      approved_at: null,
      returned_at: null,
      cancelled_at: null,
    }

    it('shows the reversed-direction menu item on a working day', async () => {
      vi.spyOn(attendanceApi, 'fetchPunches').mockResolvedValue([])
      renderPage([recordedDay])

      await screen.findByText('7月6日の勤怠')
      await userEvent.click(screen.getByRole('button', { name: 'この日の操作' }))
      expect(screen.queryByRole('menuitem', { name: '振替休日を申請する' })).not.toBeInTheDocument()
      expect(await screen.findByRole('menuitem', { name: 'この日を振替休日にする' })).toBeInTheDocument()
    })

    it('links to the paid-leave, special-leave, and compensatory-leave request pages with the current date', async () => {
      vi.spyOn(attendanceApi, 'fetchPunches').mockResolvedValue([])
      vi.spyOn(specialLeaveApi, 'fetchSpecialLeaveTypes').mockResolvedValue([
        { id: '0196a5c4-1111-7000-8000-000000000001', name: '慶弔', is_active: true, requires_grant: false },
      ])
      renderPage([recordedDay])

      await screen.findByText('7月6日の勤怠')
      await userEvent.click(screen.getByRole('button', { name: 'この日の操作' }))

      expect(await screen.findByRole('menuitem', { name: '有給休暇を申請する' })).toHaveAttribute(
        'href',
        `/paid-leave?date=${date}`,
      )
      expect(screen.getByRole('menuitem', { name: '特別休暇を申請する' })).toHaveAttribute(
        'href',
        `/special-leave?date=${date}`,
      )
      expect(screen.getByRole('menuitem', { name: '代休を申請する' })).toHaveAttribute(
        'href',
        `/compensatory-leave?date=${date}`,
      )
    })

    it('shows the menu item on a legal-holiday day', async () => {
      vi.spyOn(attendanceApi, 'fetchPunches').mockResolvedValue([])
      renderPage([holidayDay])

      await screen.findByText('7月6日の勤怠')
      await userEvent.click(screen.getByRole('button', { name: 'この日の操作' }))
      expect(await screen.findByRole('menuitem', { name: '振替休日を申請する' })).toBeInTheDocument()
    })

    it('submits a shift swap request through the workflow entry with a substitute date and approver', async () => {
      vi.spyOn(attendanceApi, 'fetchPunches').mockResolvedValue([])
      vi.spyOn(usersApi, 'searchUsers').mockResolvedValue(approverSearchResult)
      vi.spyOn(shiftSwapApi, 'createShiftSwapWorkflowRequest').mockResolvedValue(createdRequest)
      renderPage([holidayDay])

      await screen.findByText('7月6日の勤怠')
      await userEvent.click(screen.getByRole('button', { name: 'この日の操作' }))
      await userEvent.click(await screen.findByRole('menuitem', { name: '振替休日を申請する' }))
      await pickDate(userEvent.setup(), '振替先日(休みになる日)', '2026-07-13')
      await userEvent.click(screen.getByLabelText('承認者'))
      await userEvent.type(screen.getByPlaceholderText('氏名またはメールアドレスで検索'), '承認者')
      await userEvent.click(await screen.findByRole('option', { name: '承認者花子(hanako@example.com)' }))
      await userEvent.click(screen.getByRole('button', { name: '申請する' }))

      await waitFor(() =>
        expect(shiftSwapApi.createShiftSwapWorkflowRequest).toHaveBeenCalledWith({
          target_date: date,
          substitute_date: '2026-07-13',
          approver_user_id: approver.id,
          reason: undefined,
        }),
      )
      await waitFor(() => expect(notify.success).toHaveBeenCalledWith('7月6日の振替休日を申請しました'))
    })

    it('allows submitting without an approver when approval is not required', async () => {
      vi.spyOn(attendanceApi, 'fetchPunches').mockResolvedValue([])
      vi.spyOn(shiftSwapApi, 'createShiftSwapRequest').mockResolvedValue(createdRequest)
      vi.spyOn(shiftSwapApi, 'createShiftSwapWorkflowRequest')
      renderPage([holidayDay], date, false)

      await screen.findByText('7月6日の勤怠')
      await userEvent.click(screen.getByRole('button', { name: 'この日の操作' }))
      await userEvent.click(await screen.findByRole('menuitem', { name: '振替休日を申請する' }))
      expect(screen.queryByText('承認者')).not.toBeInTheDocument()
      expect(screen.getByText(/承認は不要です/)).toBeInTheDocument()

      await pickDate(userEvent.setup(), '振替先日(休みになる日)', '2026-07-13')
      await userEvent.click(screen.getByRole('button', { name: '申請する' }))

      await waitFor(() =>
        expect(shiftSwapApi.createShiftSwapRequest).toHaveBeenCalledWith({
          target_date: date,
          substitute_date: '2026-07-13',
          approver_user_id: undefined,
          reason: undefined,
        }),
      )
      // 承認不要の設定では直接の申請の入口を呼び、ワークフローの入口は呼ばない。
      expect(shiftSwapApi.createShiftSwapWorkflowRequest).not.toHaveBeenCalled()
    })
  })

  describe('この日の操作の休暇の取消', () => {
    const paidLeave = (overrides: Partial<AttendanceDayLeave> = {}): AttendanceDayLeave => ({
      leave_kind: 'paid',
      unit: 'am_half',
      hours: null,
      minutes: null,
      special_leave_type_id: null,
      request_id: 'paid-request-1',
      workflow_request_id: 'workflow-1',
      request_status: 'approved',
      ...overrides,
    })
    const compensatoryLeave = (overrides: Partial<AttendanceDayLeave> = {}): AttendanceDayLeave => ({
      leave_kind: 'compensatory',
      unit: 'pm_half',
      hours: null,
      minutes: null,
      special_leave_type_id: null,
      request_id: 'compensatory-request-1',
      workflow_request_id: 'workflow-2',
      request_status: 'approved',
      ...overrides,
    })
    const specialLeave = (overrides: Partial<AttendanceDayLeave> = {}): AttendanceDayLeave => ({
      leave_kind: 'special',
      unit: 'full',
      hours: null,
      minutes: null,
      special_leave_type_id: '0196a5c4-1111-7000-8000-000000000001',
      request_id: 'special-request-1',
      workflow_request_id: 'workflow-3',
      request_status: 'approved',
      ...overrides,
    })
    const dayWith = (...leaves: AttendanceDayLeave[]): AttendanceDay => ({ ...recordedDay, leaves })
    const cancelledRequest = { status: 'cancelled' } as PaidLeaveRequest

    beforeEach(() => {
      vi.mocked(notify.success).mockClear()
      vi.spyOn(attendanceApi, 'fetchPunches').mockResolvedValue([])
      vi.spyOn(specialLeaveApi, 'fetchSpecialLeaveTypes').mockResolvedValue([
        { id: '0196a5c4-1111-7000-8000-000000000001', name: '慶弔', is_active: true, requires_grant: false },
      ])
    })

    async function openMenu() {
      await screen.findByText('7月6日の勤怠')
      await userEvent.click(screen.getByRole('button', { name: 'この日の操作' }))
    }

    it('shows no cancel item when the day has no leave, and never shows the approval-cancel wording', async () => {
      renderPage([recordedDay])
      await openMenu()

      expect(await screen.findByRole('menuitem', { name: '有給休暇を申請する' })).toBeInTheDocument()
      expect(screen.queryByRole('menuitem', { name: /を取り消す/ })).not.toBeInTheDocument()
      expect(screen.queryByText(/承認を取り消す/)).not.toBeInTheDocument()
    })

    it('shows one cancel item for each of two leaves on the same day, without the approval-cancel wording', async () => {
      renderPage([dayWith(paidLeave(), compensatoryLeave())])
      await openMenu()

      expect(await screen.findByRole('menuitem', { name: '有給休暇(午前半休)を取り消す' })).toBeEnabled()
      expect(screen.getByRole('menuitem', { name: '代休(午後半休)を取り消す' })).toBeEnabled()
      expect(screen.queryByText(/承認を取り消す/)).not.toBeInTheDocument()
    })

    it('includes the special leave type name in the item', async () => {
      renderPage([dayWith(specialLeave())])
      await openMenu()

      expect(await screen.findByRole('menuitem', { name: '特別休暇(慶弔・全休)を取り消す' })).toBeInTheDocument()
    })

    it('cancels an approved leave with one API call after confirming', async () => {
      vi.spyOn(paidLeaveApi, 'cancelPaidLeaveRequest').mockResolvedValue(cancelledRequest)
      renderPage([dayWith(paidLeave())])
      await openMenu()
      await userEvent.click(await screen.findByRole('menuitem', { name: '有給休暇(午前半休)を取り消す' }))

      expect(await screen.findByText('有給休暇(午前半休)を取り消しますか?')).toBeInTheDocument()
      expect(screen.getByText('取り消すと、消化した残数が戻ります。')).toBeInTheDocument()
      await userEvent.click(screen.getByRole('button', { name: '取り消す' }))

      await waitFor(() => expect(paidLeaveApi.cancelPaidLeaveRequest).toHaveBeenCalledTimes(1))
      expect(paidLeaveApi.cancelPaidLeaveRequest).toHaveBeenCalledWith('paid-request-1')
      expect(notify.success).toHaveBeenCalledWith('有給休暇(午前半休)を取り消しました')
      await waitFor(() => expect(screen.queryByText('有給休暇(午前半休)を取り消しますか?')).not.toBeInTheDocument())
    })

    it('shows the whole period in the confirmation when the request spans several days', async () => {
      vi.spyOn(paidLeaveApi, 'cancelPaidLeaveRequest').mockResolvedValue(cancelledRequest)
      renderPage([dayWith(paidLeave({ unit: 'full', request_dates: ['2026-08-10', '2026-08-11', '2026-08-12'] }))])
      await openMenu()
      await userEvent.click(await screen.findByRole('menuitem', { name: '有給休暇(全休)を取り消す' }))

      expect(await screen.findByText('2026-08-10〜2026-08-12(3日)の有給休暇(全休)を取り消しますか?')).toBeInTheDocument()
      await userEvent.click(screen.getByRole('button', { name: '取り消す' }))

      await waitFor(() => expect(paidLeaveApi.cancelPaidLeaveRequest).toHaveBeenCalledWith('paid-request-1'))
    })

    it('cancels a submitted (pending) leave and explains that the approval request is cancelled too', async () => {
      vi.spyOn(compensatoryLeaveApi, 'cancelCompensatoryLeaveRequest').mockResolvedValue({
        status: 'cancelled',
      } as CompensatoryLeaveRequest)
      renderPage([dayWith(compensatoryLeave({ request_status: 'submitted' }))])
      await openMenu()
      await userEvent.click(await screen.findByRole('menuitem', { name: '代休(午後半休)を取り消す' }))

      expect(await screen.findByText('取り消すと、承認の依頼も取り消されます。')).toBeInTheDocument()
      await userEvent.click(screen.getByRole('button', { name: '取り消す' }))

      await waitFor(() => expect(compensatoryLeaveApi.cancelCompensatoryLeaveRequest).toHaveBeenCalledTimes(1))
      expect(compensatoryLeaveApi.cancelCompensatoryLeaveRequest).toHaveBeenCalledWith('compensatory-request-1')
    })

    it('shows a 422 from the cancel in the dialog and keeps it open', async () => {
      vi.spyOn(specialLeaveApi, 'cancelSpecialLeaveRequest').mockRejectedValue(
        new ApiError(422, '締め済みの月の休暇は取り消せません。', {}),
      )
      renderPage([dayWith(specialLeave())])
      await openMenu()
      await userEvent.click(await screen.findByRole('menuitem', { name: '特別休暇(慶弔・全休)を取り消す' }))
      await userEvent.click(await screen.findByRole('button', { name: '取り消す' }))

      const dialog = await screen.findByRole('dialog')
      expect(await within(dialog).findByText(/締め済みの月の休暇は取り消せません。/)).toBeInTheDocument()
      expect(notify.success).not.toHaveBeenCalled()
    })

    it('disables the cancel items with a reason while the edit form is open', async () => {
      renderPage([dayWith(paidLeave())])
      await userEvent.click(await screen.findByRole('button', { name: '編集' }))
      await userEvent.click(screen.getByRole('button', { name: 'この日の操作' }))

      const item = await screen.findByRole('menuitem', { name: '有給休暇(午前半休)を取り消す' })
      expect(item).toHaveAttribute('data-disabled')
      expect(screen.getByText('編集を保存するか、キャンセルしてから取り消してください。')).toBeInTheDocument()
    })

    it('disables the cancel items with a reason on a locked day', async () => {
      renderPage([{ ...dayWith(paidLeave()), is_locked: true }])
      await openMenu()

      const item = await screen.findByRole('menuitem', { name: '有給休暇(午前半休)を取り消す' })
      expect(item).toHaveAttribute('data-disabled')
      expect(screen.getByText('月次勤怠が提出済みのため、この日は取り消せません。')).toBeInTheDocument()
    })

    describe('承認が必要な設定の承認済みの休暇は取消の申請にする', () => {
      const approver: User = {
        id: 'approver-1',
        name: '承認者花子',
        email: 'hanako@example.com',
        department: null,
        job_title: null,
        employment_status: 'active',
        last_login_at: null,
      }
      const approverSearchResult: Paginated<User> = {
        data: [approver],
        meta: { current_page: 1, last_page: 1, total: 1 },
        links: { next: null, prev: null },
      }
      const requestedLeave = { id: 'paid-request-1' } as PaidLeaveRequest

      async function pickApprover() {
        await userEvent.click(screen.getByLabelText('承認者'))
        await userEvent.type(screen.getByPlaceholderText('氏名またはメールアドレスで検索'), '承認者')
        await userEvent.click(await screen.findByRole('option', { name: '承認者花子(hanako@example.com)' }))
      }

      beforeEach(() => {
        vi.spyOn(usersApi, 'searchUsers').mockResolvedValue(approverSearchResult)
      })

      it('shows the request-cancellation item instead of the direct cancel item', async () => {
        renderPage([dayWith(paidLeave())], date, true, undefined, true)
        await openMenu()

        expect(await screen.findByRole('menuitem', { name: '有給休暇(午前半休)の取消を申請する' })).toBeEnabled()
        expect(screen.queryByRole('menuitem', { name: '有給休暇(午前半休)を取り消す' })).not.toBeInTheDocument()
      })

      it('picks an approver and calls the cancellation-requests entry once, never the direct cancel', async () => {
        vi.spyOn(paidLeaveApi, 'requestPaidLeaveCancellation').mockResolvedValue(requestedLeave)
        vi.spyOn(paidLeaveApi, 'cancelPaidLeaveRequest')
        renderPage([dayWith(paidLeave())], date, true, undefined, true)
        await openMenu()
        await userEvent.click(await screen.findByRole('menuitem', { name: '有給休暇(午前半休)の取消を申請する' }))

        expect(await screen.findByText('有給休暇(午前半休)の取消を申請します。')).toBeInTheDocument()
        expect(screen.getByText('承認されると休暇が取り消され、消化した残数が戻ります。')).toBeInTheDocument()
        // 承認者を選ぶまでは申請できず、理由を出す。
        expect(screen.getByRole('button', { name: '取消を申請する' })).toBeDisabled()
        expect(screen.getByText('承認者を選択してください。')).toBeInTheDocument()

        await pickApprover()
        await userEvent.click(screen.getByRole('button', { name: '取消を申請する' }))

        await waitFor(() => expect(paidLeaveApi.requestPaidLeaveCancellation).toHaveBeenCalledTimes(1))
        expect(paidLeaveApi.requestPaidLeaveCancellation).toHaveBeenCalledWith('paid-request-1', {
          approver_user_id: 'approver-1',
          reason: undefined,
        })
        expect(paidLeaveApi.cancelPaidLeaveRequest).not.toHaveBeenCalled()
        expect(notify.success).toHaveBeenCalledWith('有給休暇(午前半休)の取消を申請しました')
      })

      it('shows a 422 from the cancellation request in the dialog and keeps it open', async () => {
        vi.spyOn(specialLeaveApi, 'requestSpecialLeaveCancellation').mockRejectedValue(
          new ApiError(422, '締められた日を含む休暇の取消は申請できません。', {}),
        )
        renderPage([dayWith(specialLeave())], date, true, undefined, true)
        await openMenu()
        await userEvent.click(await screen.findByRole('menuitem', { name: '特別休暇(慶弔・全休)の取消を申請する' }))
        await pickApprover()
        await userEvent.click(screen.getByRole('button', { name: '取消を申請する' }))

        const dialog = await screen.findByRole('dialog')
        expect(await within(dialog).findByText(/締められた日を含む休暇の取消は申請できません。/)).toBeInTheDocument()
        expect(notify.success).not.toHaveBeenCalled()
      })

      it('disables the item with the reason while a cancellation request is pending', async () => {
        renderPage([dayWith(paidLeave({ cancellation_status: 'submitted' }))], date, true, undefined, true)
        await openMenu()

        const item = await screen.findByRole('menuitem', { name: '有給休暇(午前半休)の取消を申請する' })
        expect(item).toHaveAttribute('data-disabled')
        expect(screen.getByText('取消の申請中です。')).toBeInTheDocument()
      })

      it('keeps the withdraw wording for a submitted (pending) leave even when approval is required', async () => {
        renderPage([dayWith(compensatoryLeave({ request_status: 'submitted' }))], date, true, undefined, true)
        await openMenu()

        expect(await screen.findByRole('menuitem', { name: '代休(午後半休)を取り消す' })).toBeEnabled()
      })
    })

    it('hides the special-leave request item when there is no active special leave type', async () => {
      vi.spyOn(specialLeaveApi, 'fetchSpecialLeaveTypes').mockResolvedValue([
        { id: '0196a5c4-1111-7000-8000-000000000001', name: '慶弔', is_active: false, requires_grant: false },
      ])
      renderPage([recordedDay])
      await openMenu()

      expect(await screen.findByRole('menuitem', { name: '有給休暇を申請する' })).toBeInTheDocument()
      expect(screen.queryByRole('menuitem', { name: '特別休暇を申請する' })).not.toBeInTheDocument()
      expect(screen.getByRole('menuitem', { name: '代休を申請する' })).toBeInTheDocument()
    })
  })

  describe('勤怠の保存は休暇を扱わない', () => {
    const leaveApiSpies = () => ({
      paidFetch: vi.spyOn(paidLeaveApi, 'fetchMyPaidLeaveRequests'),
      specialFetch: vi.spyOn(specialLeaveApi, 'fetchMySpecialLeaveRequests'),
      compensatoryFetch: vi.spyOn(compensatoryLeaveApi, 'fetchMyCompensatoryLeaveRequests'),
      paidCancel: vi.spyOn(paidLeaveApi, 'cancelPaidLeaveRequest'),
      specialCancel: vi.spyOn(specialLeaveApi, 'cancelSpecialLeaveRequest'),
      compensatoryCancel: vi.spyOn(compensatoryLeaveApi, 'cancelCompensatoryLeaveRequest'),
      paidCreate: vi.spyOn(paidLeaveApi, 'createPaidLeaveRequest'),
      specialCreate: vi.spyOn(specialLeaveApi, 'createSpecialLeaveRequest'),
      compensatoryCreate: vi.spyOn(compensatoryLeaveApi, 'createCompensatoryLeaveRequest'),
      paidCreateWorkflow: vi.spyOn(paidLeaveApi, 'createPaidLeaveWorkflowRequest'),
      specialCreateWorkflow: vi.spyOn(specialLeaveApi, 'createSpecialLeaveWorkflowRequest'),
      compensatoryCreateWorkflow: vi.spyOn(compensatoryLeaveApi, 'createCompensatoryLeaveWorkflowRequest'),
    })
    const specialLeaveDay: AttendanceDay = {
      ...recordedDay,
      leaves: [
        {
          leave_kind: 'special',
          unit: 'hourly',
          hours: 2,
          minutes: 120,
          special_leave_type_id: '0196a5c4-1111-7000-8000-000000000001',
          request_id: 'special-request-1',
          workflow_request_id: 'workflow-3',
          request_status: 'approved',
        },
      ],
    }

    beforeEach(() => {
      vi.mocked(notify.success).mockClear()
    })

    it('does not read or change leave requests when saving a day edit, even for a day with an approved leave', async () => {
      vi.spyOn(attendanceApi, 'fetchPunches').mockResolvedValue([])
      vi.spyOn(attendanceApi, 'updateAttendanceDay').mockResolvedValue(specialLeaveDay)
      const spies = leaveApiSpies()
      renderPage([specialLeaveDay])

      await userEvent.click(await screen.findByRole('button', { name: '編集' }))
      await userEvent.type(screen.getByLabelText('修正理由'), '打刻ミスの修正')
      await userEvent.click(screen.getByRole('button', { name: '保存' }))

      await waitFor(() => expect(attendanceApi.updateAttendanceDay).toHaveBeenCalledTimes(1))
      await waitFor(() => expect(notify.success).toHaveBeenCalledWith('7月6日の勤怠を保存しました'))
      for (const spy of Object.values(spies)) expect(spy).not.toHaveBeenCalled()
    })

    it('does not call leave APIs when creating a day', async () => {
      vi.spyOn(attendanceApi, 'fetchPunches').mockResolvedValue([])
      vi.spyOn(attendanceApi, 'createAttendanceDay').mockResolvedValue(recordedDay)
      const spies = leaveApiSpies()
      renderPage([])

      await userEvent.type(await screen.findByLabelText('作成理由'), '打刻漏れ')
      await userEvent.click(screen.getByRole('button', { name: '作成' }))

      await waitFor(() => expect(attendanceApi.createAttendanceDay).toHaveBeenCalledTimes(1))
      for (const spy of Object.values(spies)) expect(spy).not.toHaveBeenCalled()
    })
  })

  describe('422の項目エラー', () => {
    const SERVER_MESSAGE = 'サーバーの最初のエラー文'
    const HEADING = '入力内容を確認してください。'
    const activePunch: AttendancePunch = {
      id: 'punch-10',
      user_id: 'user-1',
      work_date: date,
      punch_type: 'clock_in',
      punched_at: `${date}T09:30:00+09:00`,
      source: 'web',
      is_time_specified: null,
      note: null,
      status: 'active',
      correction_reason: null,
      corrected_by_user_id: null,
      corrected_at: null,
      superseded_by_punch_id: null,
      created_at: null,
    }

    /** `keys`と未知のキー1つを含む422。メッセージはキーごとに一意。 */
    function unprocessable(keys: string[]) {
      return new ApiError(
        422,
        SERVER_MESSAGE,
        Object.fromEntries([...keys, 'unknown_key'].map((key) => [key, [`msg:${key}`]])),
      )
    }

    function expectEachMessageOnce(keys: string[]) {
      for (const key of [...keys, 'unknown_key']) {
        expect(screen.getAllByText(`msg:${key}`)).toHaveLength(1)
      }
      expect(screen.getByText(HEADING)).toBeInTheDocument()
      expect(screen.queryByText(SERVER_MESSAGE)).not.toBeInTheDocument()
    }

    const dayKeys = [
      'actual_start_at',
      'actual_end_at',
      'work_type',
      'work_location_type',
      'note',
      'reason',
      'breaks.0.start',
      'breaks.0.end',
      'leave_segments.0.start',
      'leave_segments.0.end',
      'leave_segments.0.note',
    ]

    async function addLeaveSegment() {
      await userEvent.click(screen.getByRole('button', { name: '遅刻・早退を追加' }))
      await pickDateTime(userEvent.setup(), '遅刻・早退開始(日付)', '遅刻・早退開始(時刻)', `${date}T09:00`)
      await pickDateTime(userEvent.setup(), '遅刻・早退終了(日付)', '遅刻・早退終了(時刻)', `${date}T11:00`)
    }

    it('shows each field error of the day edit form once, under its field or row', async () => {
      vi.spyOn(attendanceApi, 'fetchPunches').mockResolvedValue([])
      vi.spyOn(attendanceApi, 'updateAttendanceDay').mockRejectedValue(unprocessable(dayKeys))
      renderPage([recordedDay])

      await userEvent.click(await screen.findByRole('button', { name: '編集' }))
      await addLeaveSegment()
      await userEvent.type(screen.getByLabelText('修正理由'), '打刻ミスの修正')
      await userEvent.click(screen.getByRole('button', { name: '保存' }))

      await screen.findByText(HEADING)
      expectEachMessageOnce(dayKeys)
      expect(screen.getByLabelText('修正理由')).toHaveAccessibleDescription('msg:reason')
    })

    it('shows each field error of the day create form once, under its field or row', async () => {
      vi.spyOn(attendanceApi, 'fetchPunches').mockResolvedValue([])
      vi.spyOn(attendanceApi, 'fetchAttendanceDayDefaults').mockResolvedValue({
        source: 'none',
        actual_start_at: null,
        actual_end_at: null,
        breaks: [],
      })
      vi.spyOn(attendanceApi, 'createAttendanceDay').mockRejectedValue(unprocessable(dayKeys))
      renderPage([])

      await screen.findByText('この日の勤怠記録はまだありません。実績を入力して作成できます。')
      await userEvent.click(screen.getByRole('button', { name: '休憩を追加' }))
      await pickDateTime(userEvent.setup(), '休憩開始(日付)', '休憩開始(時刻)', `${date}T12:00`)
      await addLeaveSegment()
      await userEvent.type(screen.getByLabelText('作成理由'), '実績の入力漏れ')
      await userEvent.click(screen.getByRole('button', { name: '作成' }))

      await screen.findByText(HEADING)
      expectEachMessageOnce(dayKeys)
    })

    it('shows each field error of the calculation adjust form once', async () => {
      const keys = [
        'prescribed_work_minutes',
        'statutory_within_overtime_minutes',
        'statutory_excess_overtime_minutes',
        'legal_holiday_work_minutes',
        'prescribed_holiday_work_minutes',
        'payroll_work_minutes',
        'late_night_prescribed_work_minutes',
        'late_night_statutory_within_overtime_minutes',
        'late_night_statutory_excess_overtime_minutes',
        'late_night_legal_holiday_work_minutes',
        'late_night_prescribed_holiday_work_minutes',
        'reason',
      ]
      vi.spyOn(attendanceApi, 'fetchPunches').mockResolvedValue([])
      vi.spyOn(attendanceApi, 'adjustAttendanceDailyCalculation').mockRejectedValue(unprocessable(keys))
      renderPage([recordedDay])

      await userEvent.click(await screen.findByRole('button', { name: '集計値を修正' }))
      await userEvent.type(screen.getByLabelText('補正理由'), '補正')
      await userEvent.click(screen.getByRole('button', { name: '補正を保存' }))

      await screen.findByText(HEADING)
      expectEachMessageOnce(keys)
    })

    it('shows a missing delete reason under the reason field only after submitting', async () => {
      vi.spyOn(attendanceApi, 'fetchPunches').mockResolvedValue([])
      const deleteSpy = vi.spyOn(attendanceApi, 'deleteAttendanceDay').mockResolvedValue({ deleted: true })
      renderPage([recordedDay])

      await userEvent.click(await screen.findByRole('button', { name: '削除' }))
      expect(screen.queryByText('削除理由を入力してください。')).not.toBeInTheDocument()
      await userEvent.click(screen.getByRole('button', { name: '削除する' }))

      expect(await screen.findAllByText('削除理由を入力してください。')).toHaveLength(1)
      expect(screen.getByLabelText('削除理由', { selector: 'input' })).toHaveAccessibleDescription('削除理由を入力してください。')
      expect(deleteSpy).not.toHaveBeenCalled()
    })

    it('shows each field error of the day delete dialog once', async () => {
      const keys = ['reason', 'punch_log_action']
      vi.spyOn(attendanceApi, 'fetchPunches').mockResolvedValue([])
      vi.spyOn(attendanceApi, 'deleteAttendanceDay').mockRejectedValue(unprocessable(keys))
      renderPage([recordedDay])

      await userEvent.click(await screen.findByRole('button', { name: '削除' }))
      await userEvent.type(screen.getByLabelText('削除理由'), '二重入力')
      await userEvent.click(screen.getByRole('button', { name: '削除する' }))

      await screen.findByText(HEADING)
      expectEachMessageOnce(keys)
    })

    it('shows each field error of the punch add form once', async () => {
      const keys = ['punch_type', 'punched_at']
      vi.spyOn(attendanceApi, 'fetchPunches').mockResolvedValue([])
      vi.spyOn(attendanceApi, 'createPunch').mockRejectedValue(unprocessable(keys))
      renderPage([recordedDay])

      await userEvent.click(await screen.findByRole('button', { name: 'ログを編集' }))
      await pickDateTime(userEvent.setup(), '追加する日時(日付)', '追加する日時(時刻)', `${date}T18:00`)
      await userEvent.click(screen.getByRole('button', { name: '打刻を追加' }))

      await screen.findByText(HEADING)
      expectEachMessageOnce(keys)
    })

    it('shows each field error of the punch correct form once', async () => {
      const keys = ['punch_type', 'punched_at', 'reason']
      vi.spyOn(attendanceApi, 'fetchPunches').mockResolvedValue([activePunch])
      vi.spyOn(attendanceApi, 'correctPunch').mockRejectedValue(unprocessable(keys))
      renderPage([recordedDay])

      await userEvent.click(await screen.findByRole('button', { name: 'ログを編集' }))
      await userEvent.click(screen.getByRole('button', { name: '訂正' }))
      await userEvent.type(screen.getByLabelText('訂正理由'), '訂正')
      await userEvent.click(screen.getByRole('button', { name: '訂正を保存' }))

      await screen.findByText(HEADING)
      expectEachMessageOnce(keys)
    })

    it('shows the reason error of the punch delete dialog once', async () => {
      const keys = ['reason']
      vi.spyOn(attendanceApi, 'fetchPunches').mockResolvedValue([activePunch])
      vi.spyOn(attendanceApi, 'deletePunch').mockRejectedValue(unprocessable(keys))
      renderPage([recordedDay])

      await userEvent.click(await screen.findByRole('button', { name: 'ログを編集' }))
      await userEvent.click(screen.getAllByRole('button', { name: '削除' }).at(-1)!)
      await userEvent.type(screen.getByLabelText('削除理由', { selector: 'input[placeholder="削除理由(必須)"]' }), '誤打刻')
      await userEvent.click(screen.getByRole('button', { name: '削除する' }))

      await screen.findByText(HEADING)
      expectEachMessageOnce(keys)
    })

    describe('振替休日申請', () => {
      const holidayDay: AttendanceDay = { ...recordedDay, day_classification: 'legal_holiday' }
      const approver: User = {
        id: 'approver-1',
        name: '承認者花子',
        email: 'hanako@example.com',
        department: null,
        job_title: null,
        employment_status: 'active',
        last_login_at: null,
      }

      async function openAndSubmit(withApprover: boolean) {
        await screen.findByText('7月6日の勤怠')
        await userEvent.click(screen.getByRole('button', { name: 'この日の操作' }))
        await userEvent.click(await screen.findByRole('menuitem', { name: '振替休日を申請する' }))
        await pickDate(userEvent.setup(), '振替先日(休みになる日)', '2026-07-13')
        if (withApprover) {
          await userEvent.click(screen.getByLabelText('承認者'))
          await userEvent.type(screen.getByPlaceholderText('氏名またはメールアドレスで検索'), '承認者')
          await userEvent.click(await screen.findByRole('option', { name: '承認者花子(hanako@example.com)' }))
        }
        await userEvent.click(screen.getByRole('button', { name: '申請する' }))
      }

      beforeEach(() => {
        vi.spyOn(attendanceApi, 'fetchPunches').mockResolvedValue([])
        vi.spyOn(usersApi, 'searchUsers').mockResolvedValue({
          data: [approver],
          meta: { current_page: 1, last_page: 1, total: 1 },
          links: { next: null, prev: null },
        })
      })

      it('shows each field error once when approval is required', async () => {
        const keys = ['substitute_date', 'approver_user_id', 'reason']
        vi.spyOn(shiftSwapApi, 'createShiftSwapWorkflowRequest').mockRejectedValue(unprocessable(keys))
        renderPage([holidayDay], date, true)

        await openAndSubmit(true)

        await screen.findByText(HEADING)
        expectEachMessageOnce(keys)
      })

      it('keeps the approver error in the summary when the approver field is not shown', async () => {
        const keys = ['substitute_date', 'reason']
        vi.spyOn(shiftSwapApi, 'createShiftSwapRequest').mockRejectedValue(unprocessable([...keys, 'approver_user_id']))
        renderPage([holidayDay], date, false)

        await openAndSubmit(false)

        await screen.findByText(HEADING)
        expectEachMessageOnce([...keys, 'approver_user_id'])
      })
    })
  })
})
