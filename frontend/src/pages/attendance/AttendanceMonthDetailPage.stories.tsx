import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import type { Meta, StoryObj } from '@storybook/react-vite'
import { fn } from 'storybook/test'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import type {
  AttendanceDay,
  AttendanceMonth,
  AttendanceMonthlyCalculationTotals,
  Paginated,
  RequestType,
  User,
  UserWorkStyleMonthlyAssignment,
} from '../../api/types'
import { AuthContext, type AuthContextValue } from '../../auth/AuthContext'
import { AttendanceMonthDetailPage } from './AttendanceMonthDetailPage'

const yearMonth = '2026-07'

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

const authValue: AuthContextValue = {
  user: currentUser,
  status: 'authenticated',
  login: fn(),
  completeLogin: fn(),
  applySession: fn(),
  logout: fn(),
}

const workStyleAssignments: UserWorkStyleMonthlyAssignment[] = ['2026-05', '2026-06', '2026-07', '2026-08'].map((ym, i) => ({
  id: `assignment-${i + 1}`,
  user_id: 'user-1',
  year_month: ym,
  work_style_id: 'work-style-1',
  assigned_by_user_id: 'admin-1',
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

const emptyUsers: Paginated<User> = {
  data: [],
  meta: { current_page: 1, last_page: 1, total: 0 },
  links: { next: null, prev: null },
}

const month: AttendanceMonth = {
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

const monthlyCalculationTotals: AttendanceMonthlyCalculationTotals = {
  work_minutes: 2820,
  payroll_work_minutes: 2820,
  prescribed_work_minutes: 2400,
  statutory_within_overtime_minutes: 60,
  statutory_excess_overtime_minutes: 360,
  statutory_excess_overtime_within_60h_minutes: 360,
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

const days: AttendanceDay[] = [
  {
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
  },
]

function withSeeded(monthData: { days: AttendanceDay[]; month: AttendanceMonth | null }) {
  const queryClient = new QueryClient({ defaultOptions: { queries: { staleTime: Infinity, retry: false } } })
  queryClient.setQueryData(['attendance', 'month', yearMonth], {
    ...monthData,
    flex_settlement_summary: null,
    monthly_calculation_totals: monthlyCalculationTotals,
  })
  queryClient.setQueryData(['users', 'search', '', 100, ''], emptyUsers)
  queryClient.setQueryData(['request-types', false], [revertType])
  queryClient.setQueryData(['user-work-style-monthly-assignments', currentUser.id], workStyleAssignments)

  return function Decorator() {
    return (
      <AuthContext.Provider value={authValue}>
        <QueryClientProvider client={queryClient}>
          <MemoryRouter initialEntries={[`/attendance/months/${yearMonth}`]}>
            <Routes>
              <Route path="/attendance/months/:yearMonth" element={<AttendanceMonthDetailPage />} />
            </Routes>
          </MemoryRouter>
        </QueryClientProvider>
      </AuthContext.Provider>
    )
  }
}

const meta = {
  title: 'Pages/Attendance/AttendanceMonthDetailPage',
  component: AttendanceMonthDetailPage,
} satisfies Meta<typeof AttendanceMonthDetailPage>

export default meta
type Story = StoryObj<typeof meta>

export const NotSubmitted: Story = {
  render: withSeeded({ days, month }),
}

export const Approved: Story = {
  render: withSeeded({ days, month: { ...month, status: 'approved' } }),
}

export const RejectedByApprover: Story = {
  render: withSeeded({
    days,
    month: { ...month, status: 'returned', is_rejection: true, return_comment: '打刻漏れの説明が不足しています' },
  }),
}

export const WithCompensatoryLeaveWarning: Story = {
  render: withSeeded({
    days,
    month: {
      ...month,
      compensatory_leave_warnings: ['2026-08-02 の休日出勤の実績が取り消されたため、既に使用した代休との整合性を確認してください。'],
    },
  }),
}
