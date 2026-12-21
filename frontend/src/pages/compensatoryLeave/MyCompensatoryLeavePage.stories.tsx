import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { AuthContext, type AuthContextValue } from '../../auth/AuthContext'
import type { Meta, StoryObj } from '@storybook/react-vite'
import { fn } from 'storybook/test'
import { MemoryRouter } from 'react-router-dom'
import type { CompensatoryLeaveBalance, CompensatoryLeaveGrant, CompensatoryLeaveRequest, Paginated, User } from '../../api/types'
import { MyCompensatoryLeavePage } from './MyCompensatoryLeavePage'

const grants: CompensatoryLeaveGrant[] = [
  {
    id: 'grant-1',
    user_id: '11111111-1111-1111-1111-111111111111',
    source: 'attendance',
    attendance_day_id: 'day-1',
    work_date: '2026-07-05',
    status: 'confirmed',
    granted_days: 1,
    granted_minutes: null,
    used_days: 0,
    used_minutes: null,
    remaining_days: 1,
    remaining_minutes: null,
    confirmed_at: '2026-07-06T00:00:00+09:00',
    expires_on: '2026-12-31',
    grant_reason: null,
    is_provisional: false,
  },
  {
    id: 'grant-2',
    user_id: '11111111-1111-1111-1111-111111111111',
    source: 'attendance',
    attendance_day_id: 'day-2',
    work_date: '2026-07-20',
    status: 'confirmed',
    granted_days: 0.25,
    granted_minutes: 120,
    used_days: 0,
    used_minutes: 0,
    remaining_days: 0.25,
    remaining_minutes: 120,
    confirmed_at: '2026-07-21T00:00:00+09:00',
    expires_on: '2026-12-31',
    grant_reason: null,
    is_provisional: false,
  },
]

/** 仮付与(休日出勤の月の月次勤怠を提出する前)の付与。消化の充当先にはならない。 */
const provisionalGrant: CompensatoryLeaveGrant = {
  id: 'grant-3',
  user_id: '11111111-1111-1111-1111-111111111111',
  source: 'attendance',
  attendance_day_id: 'day-3',
  work_date: '2026-08-02',
  status: 'draft',
  granted_days: 1,
  granted_minutes: null,
  used_days: 0,
  used_minutes: null,
  remaining_days: 1,
  remaining_minutes: null,
  confirmed_at: null,
  expires_on: null,
  grant_reason: null,
  is_provisional: true,
}

/** 残数APIの応答(compensatory)。残数・未充当は画面でそのまま表示する値。 */
const balance: CompensatoryLeaveBalance = {
  total_remaining_days: 1.25,
  total_remaining_minutes: 0,
  provisional_remaining_days: 0,
  provisional_remaining_minutes: 0,
  unallocated_days: 0,
  unallocated_minutes: 0,
  grants,
}

const emptyBalance: CompensatoryLeaveBalance = {
  total_remaining_days: 0,
  total_remaining_minutes: 0,
  provisional_remaining_days: 0,
  provisional_remaining_minutes: 0,
  unallocated_days: 0,
  unallocated_minutes: 0,
  grants: [],
}

const balanceWithProvisionalAndUnallocated: CompensatoryLeaveBalance = {
  total_remaining_days: 1.75,
  total_remaining_minutes: 0,
  provisional_remaining_days: 0.5,
  provisional_remaining_minutes: 0,
  unallocated_days: 0.5,
  unallocated_minutes: 0,
  grants: [...grants, provisionalGrant],
}

const requests: CompensatoryLeaveRequest[] = [
  {
    id: 'request-1',
    user_id: '11111111-1111-1111-1111-111111111111',
    status: 'submitted',
    leave_type: 'full',
    target_date: '2026-08-10',
    dates: ['2026-08-10'],
    hours: null,
    requested_days: 1,
    requested_minutes: null,
    reason: '振替のため',
    submitted_at: '2026-08-01T00:00:00+09:00',
    approved_at: null,
    returned_at: null,
    cancelled_at: null,
    workflow_request_id: null,
  },
  {
    id: 'request-2',
    user_id: '11111111-1111-1111-1111-111111111111',
    status: 'approved',
    leave_type: 'hourly',
    target_date: '2026-07-25',
    dates: ['2026-07-25'],
    hours: 2,
    requested_days: 0.25,
    requested_minutes: 120,
    reason: null,
    submitted_at: '2026-07-20T00:00:00+09:00',
    approved_at: '2026-07-21T00:00:00+09:00',
    returned_at: null,
    cancelled_at: null,
    workflow_request_id: null,
  },
]

const emptyUsers: Paginated<User> = {
  data: [],
  meta: { current_page: 1, last_page: 1, total: 0 },
  links: { next: null, prev: null },
}

const authValue: AuthContextValue = {
  user: {
    id: '11111111-1111-1111-1111-111111111111',
    name: '本人太郎',
    email: 'taro@example.com',
    department: null,
    job_title: null,
    employment_status: 'active',
    last_login_at: null,
  },
  status: 'authenticated',
  login: fn(),
  completeLogin: fn(),
  applySession: fn(),
  logout: fn(),
}

function withSeeded(
  grantData: CompensatoryLeaveGrant[],
  requestData: CompensatoryLeaveRequest[],
  balanceData: CompensatoryLeaveBalance,
) {
  const queryClient = new QueryClient({ defaultOptions: { queries: { staleTime: Infinity, retry: false } } })
  queryClient.setQueryData(['compensatory-leave', 'grants', 'mine'], grantData)
  queryClient.setQueryData(['compensatory-leave', 'balance', 'mine'], balanceData)
  // 一覧フックのキーはパラメータ({ page })を含む([...MY_REQUESTS_KEY, params])。
  queryClient.setQueryData(['compensatory-leave', 'requests', 'mine', { page: 1 }], {
    data: requestData,
    meta: { current_page: 1, last_page: 1, total: requestData.length },
    links: { next: null, prev: null },
  })
  queryClient.setQueryData(['users', 'search', '', 100, ''], emptyUsers)

  return function Decorator() {
    return (
      <QueryClientProvider client={queryClient}>
        <AuthContext.Provider value={authValue}>
          <MemoryRouter>
            <MyCompensatoryLeavePage />
          </MemoryRouter>
        </AuthContext.Provider>
      </QueryClientProvider>
    )
  }
}

const meta = {
  title: 'Pages/CompensatoryLeave/MyCompensatoryLeavePage',
  component: MyCompensatoryLeavePage,
} satisfies Meta<typeof MyCompensatoryLeavePage>

export default meta
type Story = StoryObj<typeof meta>

export const WithGrantsAndRequests: Story = {
  render: withSeeded(grants, requests, balance),
}

/** 仮付与があり、付与の確定を待つ未充当の代休がある状態(残数の「仮」の内訳・未充当の警告バナー・「仮」バッジ)。 */
export const WithProvisionalAndUnallocated: Story = {
  render: withSeeded([...grants, provisionalGrant], requests, balanceWithProvisionalAndUnallocated),
}

export const Empty: Story = {
  render: withSeeded([], [], emptyBalance),
}
