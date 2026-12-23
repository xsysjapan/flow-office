import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import type { Meta, StoryObj } from '@storybook/react-vite'
import { MemoryRouter } from 'react-router-dom'
import type { AttendanceMonth, Paginated, User } from '../../api/types'
import { AttendanceReferencePage } from './AttendanceReferencePage'

const emptyUsers: Paginated<User> = {
  data: [],
  meta: { current_page: 1, last_page: 1, total: 0 },
  links: { next: null, prev: null },
}

function withSeeded() {
  const queryClient = new QueryClient({ defaultOptions: { queries: { staleTime: Infinity, retry: false } } })
  queryClient.setQueryData(['users', 'search', '', 100, ''], emptyUsers)

  return function Decorator() {
    return (
      <QueryClientProvider client={queryClient}>
        <MemoryRouter initialEntries={['/admin/attendance']}>
          <AttendanceReferencePage />
        </MemoryRouter>
      </QueryClientProvider>
    )
  }
}

const targetUser = { id: 'user-1', name: '対象社員', email: 'taisho@example.com', department: null, job_title: null }
const yearMonth = '2026-07'

function withCompensatoryLeaveWarning() {
  const queryClient = new QueryClient({ defaultOptions: { queries: { staleTime: Infinity, retry: false } } })
  const month: AttendanceMonth = {
    workflow_request_id: null,
    id: 'month-1',
    user_id: targetUser.id,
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
    compensatory_leave_warnings: ['2026-08-02 の休日出勤の実績が取り消されたため、既に使用した代休との整合性を確認してください。'],
  }
  queryClient.setQueryData(['users', 'by-ids', [targetUser.id]], { data: [targetUser], meta: { current_page: 1, last_page: 1, total: 1 }, links: { next: null, prev: null } })
  queryClient.setQueryData(['attendance', 'month', yearMonth, targetUser.id], {
    days: [],
    month,
    flex_settlement_summary: null,
    monthly_calculation_totals: null,
  })

  return function Decorator() {
    return (
      <QueryClientProvider client={queryClient}>
        <MemoryRouter initialEntries={[`/admin/attendance?userId=${targetUser.id}&yearMonth=${yearMonth}`]}>
          <AttendanceReferencePage />
        </MemoryRouter>
      </QueryClientProvider>
    )
  }
}

const meta = {
  title: 'Pages/Attendance/AttendanceReferencePage',
  component: AttendanceReferencePage,
} satisfies Meta<typeof AttendanceReferencePage>

export default meta
type Story = StoryObj<typeof meta>

export const NoEmployeeSelected: Story = {
  render: withSeeded(),
}

export const WithCompensatoryLeaveWarning: Story = {
  render: withCompensatoryLeaveWarning(),
}
