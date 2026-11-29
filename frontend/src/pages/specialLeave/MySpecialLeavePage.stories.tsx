import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { AuthContext, type AuthContextValue } from '../../auth/AuthContext'
import type { Meta, StoryObj } from '@storybook/react-vite'
import { fn } from 'storybook/test'
import { MemoryRouter } from 'react-router-dom'
import type { Paginated, SpecialLeaveGrant, SpecialLeaveRequest, SpecialLeaveType, User } from '../../api/types'
import { MySpecialLeavePage } from './MySpecialLeavePage'

const types: SpecialLeaveType[] = [
  { id: '0196a5c4-1111-7000-8000-000000000001', name: '誕生日休暇', is_active: true, requires_grant: true },
  { id: '0196a5c4-2222-7000-8000-000000000002', name: 'リフレッシュ休暇', is_active: true, requires_grant: true },
]

const grants: SpecialLeaveGrant[] = [
  {
    id: 'grant-1',
    user_id: '11111111-1111-1111-1111-111111111111',
    special_leave_type_id: '0196a5c4-1111-7000-8000-000000000001',
    special_leave_type_name: '誕生日休暇',
    granted_on: '2026-07-01',
    expires_on: '2026-12-31',
    granted_days: 3,
    used_days: 1,
    remaining_days: 2,
    grant_reason: '誕生月付与',
    status: 'active',
    revoked_at: null,
    revoked_by_user_id: null,
    revoke_reason: null,
  },
  {
    id: 'grant-2',
    user_id: '11111111-1111-1111-1111-111111111111',
    special_leave_type_id: '0196a5c4-2222-7000-8000-000000000002',
    special_leave_type_name: 'リフレッシュ休暇',
    granted_on: '2026-04-01',
    expires_on: null,
    granted_days: 5,
    used_days: 0,
    remaining_days: 5,
    grant_reason: null,
    status: 'active',
    revoked_at: null,
    revoked_by_user_id: null,
    revoke_reason: null,
  },
]

const requests: SpecialLeaveRequest[] = [
  {
    id: 'request-1',
    user_id: '11111111-1111-1111-1111-111111111111',
    special_leave_type_id: '0196a5c4-1111-7000-8000-000000000001',
    special_leave_type_name: '誕生日休暇',
    status: 'submitted',
    leave_type: 'full',
    target_date: '2026-08-10',
    dates: ['2026-08-10'],
    hours: null,
    requested_days: 1,
    reason: '誕生日のため',
    submitted_at: '2026-08-01T00:00:00+09:00',
    approved_at: null,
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

function withSeeded(typeData: SpecialLeaveType[], grantData: SpecialLeaveGrant[], requestData: SpecialLeaveRequest[]) {
  const queryClient = new QueryClient({ defaultOptions: { queries: { staleTime: Infinity, retry: false } } })
  queryClient.setQueryData(['special-leave', 'types'], typeData)
  queryClient.setQueryData(['special-leave', 'grants', 'mine'], grantData)
  queryClient.setQueryData(['special-leave', 'requests', 'mine'], requestData)
  queryClient.setQueryData(['users', 'search', '', 100, ''], emptyUsers)

  return function Decorator() {
    return (
      <QueryClientProvider client={queryClient}>
        <AuthContext.Provider value={authValue}>
          <MemoryRouter>
            <MySpecialLeavePage />
          </MemoryRouter>
        </AuthContext.Provider>
      </QueryClientProvider>
    )
  }
}

const meta = {
  title: 'Pages/SpecialLeave/MySpecialLeavePage',
  component: MySpecialLeavePage,
} satisfies Meta<typeof MySpecialLeavePage>

export default meta
type Story = StoryObj<typeof meta>

export const WithGrantsAndRequests: Story = {
  render: withSeeded(types, grants, requests),
}

export const Empty: Story = {
  render: withSeeded(types, [], []),
}
