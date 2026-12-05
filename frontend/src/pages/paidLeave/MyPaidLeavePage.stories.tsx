import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { AuthContext, type AuthContextValue } from '../../auth/AuthContext'
import type { Meta, StoryObj } from '@storybook/react-vite'
import { fn } from 'storybook/test'
import { MemoryRouter } from 'react-router-dom'
import type { Paginated, PaidLeaveGrant, PaidLeaveRequest, User } from '../../api/types'
import { MyPaidLeavePage } from './MyPaidLeavePage'

const grants: PaidLeaveGrant[] = [
  {
    id: 'grant-1',
    user_id: '11111111-1111-1111-1111-111111111111',
    granted_on: '2025-04-01',
    expires_on: '2027-03-31',
    granted_days: 10,
    used_days: 3,
    remaining_days: 7,
    grant_reason: '法定付与',
    status: 'active',
    revoked_at: null,
    revoked_by_user_id: null,
    revoke_reason: null,
  },
  {
    id: 'grant-2',
    user_id: '11111111-1111-1111-1111-111111111111',
    granted_on: '2026-04-01',
    expires_on: '2028-03-31',
    granted_days: 11,
    used_days: 0,
    remaining_days: 11,
    grant_reason: null,
    status: 'active',
    revoked_at: null,
    revoked_by_user_id: null,
    revoke_reason: null,
  },
]

const requests: PaidLeaveRequest[] = [
  {
    id: 'request-period',
    user_id: '11111111-1111-1111-1111-111111111111',
    status: 'submitted',
    leave_type: 'full',
    target_date: '2026-08-10',
    dates: ['2026-08-10', '2026-08-11', '2026-08-12'],
    hours: null,
    requested_days: 3,
    reason: null,
    submitted_at: '2026-08-01T00:00:00+09:00',
    approved_at: null,
    returned_at: null,
    cancelled_at: null,
    workflow_request_id: null,
  },
  {
    id: 'request-1',
    user_id: '11111111-1111-1111-1111-111111111111',
    status: 'submitted',
    leave_type: 'full',
    target_date: '2026-08-10',
    dates: ['2026-08-10'],
    hours: null,
    requested_days: 1,
    reason: '私用のため',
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
    leave_type: 'am_half',
    target_date: '2026-07-20',
    dates: ['2026-07-20'],
    hours: null,
    requested_days: 0.5,
    reason: null,
    submitted_at: '2026-07-01T00:00:00+09:00',
    approved_at: '2026-07-02T00:00:00+09:00',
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

function withSeeded(grantData: PaidLeaveGrant[], requestData: PaidLeaveRequest[]) {
  const queryClient = new QueryClient({ defaultOptions: { queries: { staleTime: Infinity, retry: false } } })
  queryClient.setQueryData(['paid-leave', 'grants', 'mine'], grantData)
  queryClient.setQueryData(['paid-leave', 'requests', 'mine'], requestData)
  queryClient.setQueryData(['users', 'search', '', 100, ''], emptyUsers)

  return function Decorator() {
    return (
      <QueryClientProvider client={queryClient}>
        <AuthContext.Provider value={authValue}>
          <MemoryRouter>
            <MyPaidLeavePage />
          </MemoryRouter>
        </AuthContext.Provider>
      </QueryClientProvider>
    )
  }
}

const meta = {
  title: 'Pages/PaidLeave/MyPaidLeavePage',
  component: MyPaidLeavePage,
} satisfies Meta<typeof MyPaidLeavePage>

export default meta
type Story = StoryObj<typeof meta>

export const WithGrantsAndRequests: Story = {
  render: withSeeded(grants, requests),
}

export const Empty: Story = {
  render: withSeeded([], []),
}

/** 承認済みの休暇が取消の申請中(「取消を申請中」と申請詳細への導線を出し、操作を出さない)。 */
export const WithCancellationPending: Story = {
  render: withSeeded(
    grants,
    requests.map((request) =>
      request.status === 'approved'
        ? { ...request, cancellation: { workflow_request_id: 'cancel-wf-1', status: 'submitted' as const } }
        : request,
    ),
  ),
}
