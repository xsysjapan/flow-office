import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import type { Meta, StoryObj } from '@storybook/react-vite'
import { fn } from 'storybook/test'
import { MemoryRouter } from 'react-router-dom'
import type { AttendanceMonth, Paginated, User } from '../../api/types'
import { AuthContext, type AuthContextValue } from '../../auth/AuthContext'
import { AttendanceMonthsPage } from './AttendanceMonthsPage'

const currentUser: User = {
  id: 'user-1',
  name: '本人太郎',
  email: 'taro@example.com',
  department: null,
  job_title: null,
  employment_status: 'active',
  hire_date: '2025-04-01',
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

const approver: User = {
  id: 'approver-1',
  name: '承認者花子',
  email: 'hanako@example.com',
  department: null,
  job_title: null,
  employment_status: 'active',
  last_login_at: null,
}

const emptyUsers: Paginated<User> = {
  data: [],
  meta: { current_page: 1, last_page: 1, total: 0 },
  links: { next: null, prev: null },
}

const months: AttendanceMonth[] = [
  {
    workflow_request_id: null,
    id: 'month-1',
    user_id: 'user-1',
    year_month: '2026-05',
    status: 'closed',
    approver,
    submitted_at: '2026-06-01T00:00:00+09:00',
    approved_at: '2026-06-02T00:00:00+09:00',
    returned_at: null,
    return_comment: null,
    revert_comment: null,
    closed_at: '2026-06-05T00:00:00+09:00',
    snapshot: { work_minutes: 9600 },
    legal_holiday_warnings: [],
    compensatory_leave_warnings: [],
  },
  {
    workflow_request_id: null,
    id: 'month-2',
    user_id: 'user-1',
    year_month: '2026-06',
    status: 'returned',
    approver,
    submitted_at: '2026-07-01T00:00:00+09:00',
    approved_at: null,
    returned_at: '2026-07-02T00:00:00+09:00',
    return_comment: null,
    revert_comment: null,
    closed_at: null,
    snapshot: null,
    legal_holiday_warnings: [],
    compensatory_leave_warnings: [],
  },
  {
    workflow_request_id: null,
    id: 'month-3',
    user_id: 'user-1',
    year_month: '2026-07',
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
  },
]

function withSeeded(data: AttendanceMonth[]) {
  const queryClient = new QueryClient({ defaultOptions: { queries: { staleTime: Infinity, retry: false } } })
  queryClient.setQueryData(['attendance', 'months', 'mine'], data)
  queryClient.setQueryData(['users', ''], emptyUsers)

  return function Decorator() {
    return (
      <QueryClientProvider client={queryClient}>
        <AuthContext.Provider value={authValue}>
          <MemoryRouter>
            <AttendanceMonthsPage />
          </MemoryRouter>
        </AuthContext.Provider>
      </QueryClientProvider>
    )
  }
}

const meta = {
  title: 'Pages/Attendance/AttendanceMonthsPage',
  component: AttendanceMonthsPage,
} satisfies Meta<typeof AttendanceMonthsPage>

export default meta
type Story = StoryObj<typeof meta>

export const WithMonths: Story = {
  render: withSeeded(months),
}

export const Empty: Story = {
  render: withSeeded([]),
}

export const WithCompensatoryLeaveWarning: Story = {
  render: withSeeded([
    {
      ...months[0],
      compensatory_leave_warnings: ['2026-08-02 の休日出勤の実績が取り消されたため、既に使用した代休との整合性を確認してください。'],
    },
    ...months.slice(1),
  ]),
}
