import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import type { Meta, StoryObj } from '@storybook/react-vite'
import { fn } from 'storybook/test'
import type { Paginated, User } from '../../api/types'
import { ApproverPicker } from './ApproverPicker'

const users: User[] = [
  {
    id: 'approver-1',
    name: '承認者花子',
    email: 'hanako@example.com',
    department: null,
    job_title: null,
    employment_status: 'active',
    last_login_at: null,
  },
]

const paginatedUsers: Paginated<User> = {
  data: users,
  meta: { current_page: 1, last_page: 1, total: users.length },
  links: { next: null, prev: null },
}

function withSeededValue(value: string | undefined, permission?: string) {
  const queryClient = new QueryClient({ defaultOptions: { queries: { staleTime: Infinity, retry: false } } })
  queryClient.setQueryData(['users', 'search', '', 100, permission ?? 'approval.execute', 'any-scope'], paginatedUsers)

  return function Decorator() {
    return (
      <QueryClientProvider client={queryClient}>
        <ApproverPicker id="approver" value={value} onChange={fn()} permission={permission} />
      </QueryClientProvider>
    )
  }
}

const meta = {
  title: 'Components/ApproverPicker',
  component: ApproverPicker,
} satisfies Meta<typeof ApproverPicker>

export default meta
type Story = StoryObj<typeof meta>

/** 承認を実行できる社員だけが候補に出る(未選択) */
export const Empty: Story = {
  args: { id: 'approver', value: undefined, onChange: fn() },
  render: withSeededValue(undefined),
}

/** 権限を指定した候補(アプリ利用の依頼の承認者は`oauth_client.trust`保持者に絞る)。 */
export const TrustPermission: Story = {
  args: { id: 'approver', value: undefined, onChange: fn(), permission: 'oauth_client.trust' },
  render: withSeededValue(undefined, 'oauth_client.trust'),
}
