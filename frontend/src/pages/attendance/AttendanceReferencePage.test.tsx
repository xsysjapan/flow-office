import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, useLocation } from 'react-router-dom'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import * as attendanceApi from '../../api/attendance'
import { ApiError } from '../../api/client'
import * as exportsApi from '../../api/exports'
import * as usersApi from '../../api/users'
import type {
  AttendanceDay,
  AttendanceMonth,
  AttendancePunch,
  AttendanceMonthlyCalculationTotals,
  AttendanceMonthStatus,
  Paginated,
  User,
} from '../../api/types'
import { datesInMonth, formatDate, mondayOf } from '../../utils/weekDates'
import { AttendanceReferencePage } from './AttendanceReferencePage'
import { notify } from '../../lib/notify'

vi.mock('../../lib/notify', () => ({ notify: { success: vi.fn() } }))

const targetUser: User = {
  id: '11111111-1111-4111-8111-111111111111',
  name: '対象社員',
  email: 'taisho@example.com',
  department: null,
  job_title: null,
  employment_status: 'active',
  last_login_at: null,
}

const adminUser: User = {
  id: 'admin-1',
  name: '管理者花子',
  email: 'admin@example.com',
  department: null,
  job_title: null,
  employment_status: 'active',
  last_login_at: null,
  effective_permissions: ['attendance.month_reopen', 'backoffice_task.execute', 'attendance.export'],
}

// 既定はadminUser。権限を変えるテストだけauthState.userを差し替える。
const authState = vi.hoisted(() => ({ user: undefined as User | undefined }))

vi.mock('../../auth/useAuth', () => ({
  useAuth: () => ({ user: authState.user ?? adminUser }),
}))

const paginatedUsers: Paginated<User> = {
  data: [targetUser],
  meta: { current_page: 1, last_page: 1, total: 1 },
  links: { next: null, prev: null },
}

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

function LocationProbe() {
  const location = useLocation()
  return <div data-testid="location-search">{location.search}</div>
}

function renderPage(initialEntries: string[] = ['/admin/attendance']) {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })

  return render(
    <QueryClientProvider client={queryClient}>
      <MemoryRouter initialEntries={initialEntries}>
        <AttendanceReferencePage />
        <LocationProbe />
      </MemoryRouter>
    </QueryClientProvider>,
  )
}

async function selectTargetUser() {
  await userEvent.click(await screen.findByRole('combobox'))
  await userEvent.type(await screen.findByPlaceholderText('氏名またはメールアドレスで検索'), '対象')
  await userEvent.click(await screen.findByRole('option', { name: '対象社員(taisho@example.com)' }))
}

describe('AttendanceReferencePage', () => {
  beforeEach(() => {
    vi.mocked(notify.success).mockClear()
  })

  it('does not fetch attendance data until an employee is selected', () => {
    const fetchMonth = vi.spyOn(attendanceApi, 'fetchMonth')

    renderPage()

    expect(fetchMonth).not.toHaveBeenCalled()
    expect(screen.queryByText('月次勤怠')).not.toBeInTheDocument()
  })

  it('shows the selected employees monthly attendance by default', async () => {
    vi.spyOn(usersApi, 'searchUsers').mockResolvedValue(paginatedUsers)
    vi.spyOn(attendanceApi, 'fetchMonth').mockResolvedValue({
      days: [],
      month: null,
      flex_settlement_summary: null,
      monthly_calculation_totals: zeroMonthlyCalculationTotals,
    })

    renderPage()
    await selectTargetUser()

    expect(await screen.findByText('月次勤怠')).toBeInTheDocument()
    const currentYearMonth = formatDate(new Date()).slice(0, 7)
    await waitFor(() => expect(attendanceApi.fetchMonth).toHaveBeenCalledWith(currentYearMonth, targetUser.id))
  })

  it('shows compensatory leave warnings as warning badges with the backend message', async () => {
    const message = '2026-08-02 の休日出勤の実績が取り消されたため、既に使用した代休との整合性を確認してください。'
    const currentYearMonth = formatDate(new Date()).slice(0, 7)
    vi.spyOn(usersApi, 'searchUsers').mockResolvedValue(paginatedUsers)
    vi.spyOn(attendanceApi, 'fetchMonth').mockResolvedValue({
      days: [],
      month: {
        workflow_request_id: null,
        id: 'month-1',
        user_id: targetUser.id,
        year_month: currentYearMonth,
        status: 'not_submitted',
        submitted_at: null,
        approved_at: null,
        returned_at: null,
        return_comment: null,
        revert_comment: null,
        closed_at: null,
        snapshot: null,
        legal_holiday_warnings: [],
        compensatory_leave_warnings: [message],
      },
      flex_settlement_summary: null,
      monthly_calculation_totals: zeroMonthlyCalculationTotals,
    })

    renderPage()
    await selectTargetUser()

    expect(await screen.findByText(message)).toBeInTheDocument()
  })

  it('switches to the weekly view for the selected employee', async () => {
    vi.spyOn(usersApi, 'searchUsers').mockResolvedValue(paginatedUsers)
    vi.spyOn(attendanceApi, 'fetchMonth').mockResolvedValue({
      days: [],
      month: null,
      flex_settlement_summary: null,
      monthly_calculation_totals: zeroMonthlyCalculationTotals,
    })
    vi.spyOn(attendanceApi, 'fetchWeek').mockResolvedValue([])

    renderPage()
    await selectTargetUser()
    await screen.findByText('月次勤怠')

    await userEvent.click(screen.getByRole('button', { name: '週次' }))

    expect(await screen.findByText('週次勤怠')).toBeInTheDocument()
    // 週次ビューは選択中の年月(既定では今月)の最初の週に限定される(他画面と共通の
    // AttendanceMonthReferenceTabsの挙動。「今週」ではなく対象月内の週になる)。
    const currentYearMonth = formatDate(new Date()).slice(0, 7)
    const firstDateOfMonth = datesInMonth(currentYearMonth)[0]
    const weekStart = formatDate(mondayOf(new Date(`${firstDateOfMonth}T00:00:00`)))
    await waitFor(() => expect(attendanceApi.fetchWeek).toHaveBeenCalledWith(weekStart, targetUser.id))
  })

  it('switches to the daily view and shows a message when there is no record', async () => {
    vi.spyOn(usersApi, 'searchUsers').mockResolvedValue(paginatedUsers)
    vi.spyOn(attendanceApi, 'fetchMonth').mockResolvedValue({
      days: [],
      month: null,
      flex_settlement_summary: null,
      monthly_calculation_totals: zeroMonthlyCalculationTotals,
    })
    vi.spyOn(attendanceApi, 'fetchWeek').mockResolvedValue([])

    renderPage()
    await selectTargetUser()
    await screen.findByText('月次勤怠')

    await userEvent.click(screen.getByRole('button', { name: '日次' }))

    expect(await screen.findByText('この日の勤怠記録はありません。')).toBeInTheDocument()
  })

  it('shows the daily record read-only, without edit or delete actions', async () => {
    // 日次ビューは選択中の年月(既定では今月)の1日目が初期表示になる(他画面と共通の
    // AttendanceMonthReferenceTabsの挙動。「今日」ではなく対象月の1日目になる)。
    const currentYearMonth = formatDate(new Date()).slice(0, 7)
    const firstDateOfMonth = datesInMonth(currentYearMonth)[0]
    const day: AttendanceDay = {
      id: 'day-1',
      user_id: targetUser.id,
      work_date: firstDateOfMonth,
      status: 'clocked_out',
      actual_start_at: `${firstDateOfMonth}T09:00:00+09:00`,
      actual_end_at: `${firstDateOfMonth}T18:00:00+09:00`,
      work_type: null,
      note: null,
      is_locked: false,
      breaks: [],
      calculation: null,
    }
    vi.spyOn(usersApi, 'searchUsers').mockResolvedValue(paginatedUsers)
    vi.spyOn(attendanceApi, 'fetchMonth').mockResolvedValue({
      days: [],
      month: null,
      flex_settlement_summary: null,
      monthly_calculation_totals: zeroMonthlyCalculationTotals,
    })
    vi.spyOn(attendanceApi, 'fetchWeek').mockResolvedValue([day])

    renderPage()
    await selectTargetUser()
    await screen.findByText('月次勤怠')

    await userEvent.click(screen.getByRole('button', { name: '日次' }))

    expect(await screen.findByText('退勤済み')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: '編集' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: '削除' })).not.toBeInTheDocument()
  })

  it('shows the 時刻指定 badge only on punches recorded with a specified time in the daily record', async () => {
    const currentYearMonth = formatDate(new Date()).slice(0, 7)
    const firstDateOfMonth = datesInMonth(currentYearMonth)[0]
    const day: AttendanceDay = {
      id: 'day-1',
      user_id: targetUser.id,
      work_date: firstDateOfMonth,
      status: 'clocked_out',
      actual_start_at: `${firstDateOfMonth}T09:00:00+09:00`,
      actual_end_at: `${firstDateOfMonth}T18:00:00+09:00`,
      work_type: null,
      note: null,
      is_locked: false,
      breaks: [],
      calculation: null,
    }
    const basePunch: AttendancePunch = {
      id: 'punch-1',
      user_id: targetUser.id,
      work_date: firstDateOfMonth,
      punch_type: 'clock_in',
      punched_at: `${firstDateOfMonth}T09:00:00+09:00`,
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
    vi.spyOn(usersApi, 'searchUsers').mockResolvedValue(paginatedUsers)
    vi.spyOn(attendanceApi, 'fetchMonth').mockResolvedValue({
      days: [],
      month: null,
      flex_settlement_summary: null,
      monthly_calculation_totals: zeroMonthlyCalculationTotals,
    })
    vi.spyOn(attendanceApi, 'fetchWeek').mockResolvedValue([day])
    vi.spyOn(attendanceApi, 'fetchPunches').mockResolvedValue([
      basePunch,
      { ...basePunch, id: 'punch-2', punch_type: 'clock_out', punched_at: `${firstDateOfMonth}T18:00:00+09:00`, is_time_specified: true },
      { ...basePunch, id: 'punch-3', punch_type: 'break_start', punched_at: `${firstDateOfMonth}T12:00:00+09:00`, is_time_specified: null },
    ])

    renderPage()
    await selectTargetUser()
    await screen.findByText('月次勤怠')
    await userEvent.click(screen.getByRole('button', { name: '日次' }))

    expect(await screen.findByText('時刻指定')).toBeInTheDocument()
    expect(screen.getAllByText('時刻指定')).toHaveLength(1)
    expect(within(screen.getByText('時刻指定').closest('li')!).getByText('退勤')).toBeInTheDocument()
  })

  it('lets an admin with attendance.month_reopen reopen a closed month', async () => {
    const closedMonth: AttendanceMonth = {
      workflow_request_id: null,
      id: 'month-1',
      user_id: targetUser.id,
      year_month: formatDate(new Date()).slice(0, 7),
      status: 'closed',
      submitted_at: null,
      approved_at: null,
      returned_at: null,
      return_comment: null,
      revert_comment: null,
      closed_at: `${formatDate(new Date())}T00:00:00+09:00`,
      snapshot: null,
      legal_holiday_warnings: [],
      compensatory_leave_warnings: [],
    }
    vi.spyOn(usersApi, 'searchUsers').mockResolvedValue(paginatedUsers)
    vi.spyOn(attendanceApi, 'fetchMonth').mockResolvedValue({
      days: [],
      month: closedMonth,
      flex_settlement_summary: null,
      monthly_calculation_totals: zeroMonthlyCalculationTotals,
    })
    const reopenMonth = vi.spyOn(attendanceApi, 'reopenMonth').mockResolvedValue({ ...closedMonth, status: 'approved' })

    renderPage()
    await selectTargetUser()

    const reopenButton = await screen.findByRole('button', { name: '締めを取り消す' })
    await userEvent.click(reopenButton)

    await userEvent.type(await screen.findByLabelText('取消理由'), '対象社員の取り違え')
    await userEvent.click(screen.getByRole('button', { name: '締めを取り消す' }))

    await waitFor(() => expect(reopenMonth).toHaveBeenCalledWith('month-1', '対象社員の取り違え'))
    await waitFor(() => expect(notify.success).toHaveBeenCalledWith(`${new Date().getMonth() + 1}月の勤怠の締めを取り消しました`))
  })

  it('lets an admin with backoffice_task.execute close a not-yet-closed month', async () => {
    const approvedMonth: AttendanceMonth = {
      workflow_request_id: null,
      id: 'month-2',
      user_id: targetUser.id,
      year_month: formatDate(new Date()).slice(0, 7),
      status: 'approved',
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
    vi.spyOn(usersApi, 'searchUsers').mockResolvedValue(paginatedUsers)
    vi.spyOn(attendanceApi, 'fetchMonth').mockResolvedValue({
      days: [],
      month: approvedMonth,
      flex_settlement_summary: null,
      monthly_calculation_totals: zeroMonthlyCalculationTotals,
    })
    const closeMonth = vi.spyOn(attendanceApi, 'closeMonth').mockResolvedValue({ ...approvedMonth, status: 'closed' })

    renderPage()
    await selectTargetUser()

    await userEvent.click(await screen.findByRole('button', { name: '締める' }))
    await userEvent.click(screen.getByRole('button', { name: '締めを確定する' }))

    await waitFor(() => expect(closeMonth).toHaveBeenCalledWith('month-2'))
    await waitFor(() => expect(notify.success).toHaveBeenCalledWith(`${new Date().getMonth() + 1}月の勤怠を締めました`))
  })

  it('lets an admin with attendance.export download CSV/Excel for the selected employee', async () => {
    const approvedMonth: AttendanceMonth = {
      workflow_request_id: null,
      id: 'month-3',
      user_id: targetUser.id,
      year_month: formatDate(new Date()).slice(0, 7),
      status: 'approved',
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
    vi.spyOn(usersApi, 'searchUsers').mockResolvedValue(paginatedUsers)
    vi.spyOn(attendanceApi, 'fetchMonth').mockResolvedValue({
      days: [],
      month: approvedMonth,
      flex_settlement_summary: null,
      monthly_calculation_totals: zeroMonthlyCalculationTotals,
      can_export: true,
    })
    const csvSpy = vi.spyOn(exportsApi, 'downloadAttendanceCsv').mockResolvedValue(undefined)
    const excelSpy = vi.spyOn(exportsApi, 'downloadAttendanceExcel').mockResolvedValue(undefined)

    renderPage()
    await selectTargetUser()

    await userEvent.click(await screen.findByRole('button', { name: 'CSV出力' }))
    await userEvent.click(screen.getByRole('button', { name: 'Excel出力' }))

    await waitFor(() =>
      expect(csvSpy).toHaveBeenCalledWith({
        year_month: [approvedMonth.year_month],
        user_id: [targetUser.id],
        format: 'generic',
        include_submitted: true,
      }),
    )
    expect(excelSpy).toHaveBeenCalledWith({
      year_month: [approvedMonth.year_month],
      user_id: [targetUser.id],
      include_submitted: true,
    })
  })

  describe('revert to not_submitted for an approved month', () => {
    afterEach(() => {
      authState.user = undefined
    })

    function mockMonthStatusForRevert(status: AttendanceMonthStatus) {
      const month: AttendanceMonth = {
        workflow_request_id: null,
        id: `month-revert-${status}`,
        user_id: targetUser.id,
        year_month: formatDate(new Date()).slice(0, 7),
        status,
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
      vi.spyOn(usersApi, 'searchUsers').mockResolvedValue(paginatedUsers)
      vi.spyOn(attendanceApi, 'fetchMonth').mockResolvedValue({
        days: [],
        month,
        flex_settlement_summary: null,
        monthly_calculation_totals: zeroMonthlyCalculationTotals,
      })
    }

    it('shows 未提出に戻す for an approved month when the user has attendance.confirmation_revert', async () => {
      authState.user = { ...adminUser, effective_permissions: ['attendance.confirmation_revert'] }
      mockMonthStatusForRevert('approved')

      renderPage()
      await selectTargetUser()

      expect(await screen.findByRole('button', { name: '未提出に戻す' })).toBeInTheDocument()
      expect(screen.queryByRole('button', { name: '締める' })).not.toBeInTheDocument()
    })

    it('shows 未提出に戻す next to 締める when the user has both permissions', async () => {
      authState.user = {
        ...adminUser,
        effective_permissions: ['attendance.confirmation_revert', 'backoffice_task.execute'],
      }
      mockMonthStatusForRevert('approved')

      renderPage()
      await selectTargetUser()

      expect(await screen.findByRole('button', { name: '未提出に戻す' })).toBeInTheDocument()
      expect(screen.getByRole('button', { name: '締める' })).toBeInTheDocument()
    })

    it('does not show 未提出に戻す when the user lacks attendance.confirmation_revert', async () => {
      mockMonthStatusForRevert('approved')

      renderPage()
      await selectTargetUser()

      expect(await screen.findByRole('button', { name: '締める' })).toBeInTheDocument()
      expect(screen.queryByRole('button', { name: '未提出に戻す' })).not.toBeInTheDocument()
    })

    it('does not show 未提出に戻す for a month that is not approved', async () => {
      authState.user = { ...adminUser, effective_permissions: ['attendance.confirmation_revert'] }
      mockMonthStatusForRevert('submitted')

      renderPage()
      await selectTargetUser()

      expect(await screen.findByText('月次勤怠')).toBeInTheDocument()
      expect(screen.queryByRole('button', { name: '未提出に戻す' })).not.toBeInTheDocument()
      expect(screen.queryByText('管理者操作')).not.toBeInTheDocument()
    })
  })

  describe('output card by monthly status', () => {
    const exportHint = '提出後に出力できます。'

    function attendanceMonthWithStatus(status: AttendanceMonthStatus): AttendanceMonth {
      return {
        workflow_request_id: null,
        id: `month-${status}`,
        user_id: targetUser.id,
        year_month: formatDate(new Date()).slice(0, 7),
        status,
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
    }

    /** extraでcan_exportを上書きする(既定はtrue。{}を渡すと未指定の扱いになる)。 */
    function mockMonthStatus(status: AttendanceMonthStatus, extra: { can_export?: boolean } = { can_export: true }) {
      vi.spyOn(usersApi, 'searchUsers').mockResolvedValue(paginatedUsers)
      vi.spyOn(attendanceApi, 'fetchMonth').mockResolvedValue({
        days: [],
        month: attendanceMonthWithStatus(status),
        flex_settlement_summary: null,
        monthly_calculation_totals: zeroMonthlyCalculationTotals,
        ...extra,
      })
    }

    it('hides the output card when can_export is false, even if the user has attendance.export', async () => {
      mockMonthStatus('approved', { can_export: false })

      renderPage()
      await selectTargetUser()

      expect(await screen.findByText('今月の集計')).toBeInTheDocument()
      expect(screen.queryByRole('button', { name: 'CSV出力' })).not.toBeInTheDocument()
      expect(screen.queryByRole('button', { name: 'Excel出力' })).not.toBeInTheDocument()
    })

    it('hides the output card when can_export is not provided, even if the user has attendance.export', async () => {
      mockMonthStatus('approved', {})

      renderPage()
      await selectTargetUser()

      expect(await screen.findByText('今月の集計')).toBeInTheDocument()
      expect(screen.queryByRole('button', { name: 'CSV出力' })).not.toBeInTheDocument()
      expect(screen.queryByRole('button', { name: 'Excel出力' })).not.toBeInTheDocument()
    })

    it.each(['submitted', 'approved', 'closed'] as const)(
      'enables both outputs without a hint for a %s month',
      async (status) => {
        mockMonthStatus(status)

        renderPage()
        await selectTargetUser()

        expect(await screen.findByRole('button', { name: 'CSV出力' })).toBeEnabled()
        expect(screen.getByRole('button', { name: 'Excel出力' })).toBeEnabled()
        expect(screen.queryByText(exportHint)).not.toBeInTheDocument()
      },
    )

    it.each(['returned', 'not_submitted'] as const)(
      'disables both outputs and explains the requirement for a %s month',
      async (status) => {
        mockMonthStatus(status)

        renderPage()
        await selectTargetUser()

        expect(await screen.findByRole('button', { name: 'CSV出力' })).toBeDisabled()
        expect(screen.getByRole('button', { name: 'Excel出力' })).toBeDisabled()
        expect(screen.getByText(exportHint)).toBeInTheDocument()
      },
    )

    it('requests CSV and Excel with include_submitted set to true for a submitted month', async () => {
      mockMonthStatus('submitted')
      const csvSpy = vi.spyOn(exportsApi, 'downloadAttendanceCsv').mockResolvedValue(undefined)
      const excelSpy = vi.spyOn(exportsApi, 'downloadAttendanceExcel').mockResolvedValue(undefined)

      renderPage()
      await selectTargetUser()

      await userEvent.click(await screen.findByRole('button', { name: 'CSV出力' }))
      await waitFor(() =>
        expect(csvSpy).toHaveBeenCalledWith({
          year_month: [formatDate(new Date()).slice(0, 7)],
          user_id: [targetUser.id],
          format: 'generic',
          include_submitted: true,
        }),
      )

      await userEvent.click(screen.getByRole('button', { name: 'Excel出力' }))
      await waitFor(() =>
        expect(excelSpy).toHaveBeenCalledWith({
          year_month: [formatDate(new Date()).slice(0, 7)],
          user_id: [targetUser.id],
          include_submitted: true,
        }),
      )
    })
  })
  describe('restoring the selection from the URL', () => {
    function mockApis() {
      vi.spyOn(usersApi, 'searchUsers').mockImplementation(async (_q, _perPage, _permission, ids) => {
        const data = ids ? [targetUser].filter((user) => ids.includes(user.id)) : [targetUser]
        return { ...paginatedUsers, data }
      })
      return vi.spyOn(attendanceApi, 'fetchMonth').mockResolvedValue({
        days: [],
        month: null,
        flex_settlement_summary: null,
        monthly_calculation_totals: zeroMonthlyCalculationTotals,
      })
    }

    it('shows the employee name and the year-month from userId and yearMonth', async () => {
      const fetchMonth = mockApis()

      renderPage([`/admin/attendance?userId=${targetUser.id}&yearMonth=2026-10`])

      await waitFor(() => expect(screen.getByRole('combobox')).toHaveTextContent('対象社員(taisho@example.com)'))
      await waitFor(() => expect(fetchMonth).toHaveBeenCalledWith('2026-10', targetUser.id))
    })

    it('treats the legacy user query param as userId and rewrites the URL', async () => {
      mockApis()

      renderPage([`/admin/attendance?user=${targetUser.id}`])

      await waitFor(() => expect(screen.getByRole('combobox')).toHaveTextContent('対象社員(taisho@example.com)'))
      await waitFor(() => {
        const search = screen.getByTestId('location-search').textContent ?? ''
        expect(search).toContain(`userId=${targetUser.id}`)
        expect(search).not.toContain('user=')
      })
    })

    it('shows the current month for an invalid yearMonth and removes it from the URL', async () => {
      const fetchMonth = mockApis()

      renderPage([`/admin/attendance?userId=${targetUser.id}&yearMonth=2026-13`])

      const currentYearMonth = formatDate(new Date()).slice(0, 7)
      await waitFor(() => expect(fetchMonth).toHaveBeenCalledWith(currentYearMonth, targetUser.id))
      await waitFor(() => expect(screen.getByTestId('location-search').textContent).not.toContain('yearMonth'))
      expect(screen.getByTestId('location-search').textContent).toContain(`userId=${targetUser.id}`)
    })
  })

  describe('422の項目エラー', () => {
    const SERVER_MESSAGE = 'サーバーの最初のエラー文'
    const HEADING = '入力内容を確認してください。'

    function unprocessable(keys: string[]) {
      return new ApiError(422, SERVER_MESSAGE, Object.fromEntries([...keys, 'unknown_key'].map((key) => [key, [`msg:${key}`]])))
    }

    it('shows the reopen reason error once under the reason field', async () => {
      const closedMonth: AttendanceMonth = {
        workflow_request_id: null,
        id: 'month-1',
        user_id: targetUser.id,
        year_month: formatDate(new Date()).slice(0, 7),
        status: 'closed',
        submitted_at: null,
        approved_at: null,
        returned_at: null,
        return_comment: null,
        revert_comment: null,
        closed_at: `${formatDate(new Date())}T00:00:00+09:00`,
        snapshot: null,
        legal_holiday_warnings: [],
        compensatory_leave_warnings: [],
      }
      vi.spyOn(usersApi, 'searchUsers').mockResolvedValue(paginatedUsers)
      vi.spyOn(attendanceApi, 'fetchMonth').mockResolvedValue({
        days: [],
        month: closedMonth,
        flex_settlement_summary: null,
        monthly_calculation_totals: zeroMonthlyCalculationTotals,
      })
      vi.spyOn(attendanceApi, 'reopenMonth').mockRejectedValue(unprocessable(['reason']))

      renderPage()
      await selectTargetUser()
      await userEvent.click(await screen.findByRole('button', { name: '締めを取り消す' }))
      await userEvent.type(await screen.findByLabelText('取消理由'), '取り違え')
      await userEvent.click(screen.getByRole('button', { name: '締めを取り消す' }))

      await screen.findByText(HEADING)
      expect(screen.getAllByText('msg:reason')).toHaveLength(1)
      expect(screen.getAllByText('msg:unknown_key')).toHaveLength(1)
      expect(screen.queryByText(SERVER_MESSAGE)).not.toBeInTheDocument()
    })
  })
})
