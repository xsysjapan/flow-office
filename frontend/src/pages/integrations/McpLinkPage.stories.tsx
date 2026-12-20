import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import type { Meta, StoryObj } from '@storybook/react-vite'
import { MemoryRouter } from 'react-router-dom'
import type { McpLinkRequest } from '../../api/types'
import { McpLinkPage } from './McpLinkPage'

const REQUEST = 'signed.jwt.value'

const linkRequest: McpLinkRequest = {
  client_name: 'Claude',
  verified: true,
  certified_by_org: false,
  can_certify: false,
  redirect_host: 'claude.ai',
  scopes: [
    { key: 'profile:self:read', label: '自分のプロフィール情報の閲覧', required: true, write: false },
    { key: 'attendance:self:read', label: '自分の勤怠情報の閲覧', required: false, write: false },
    { key: 'attendance:self:clock', label: '自分の打刻(出勤・休憩・退勤)', required: false, write: true },
    { key: 'attendance:self:update', label: '自分の日次勤怠の編集', required: false, write: true },
  ],
  cancel_url: 'https://claude.ai/callback?error=access_denied&nonce=abc',
}

function withSeeded(data: McpLinkRequest) {
  const queryClient = new QueryClient({ defaultOptions: { queries: { staleTime: Infinity, retry: false } } })
  queryClient.setQueryData(['integrations', 'mcp-link-request', REQUEST], { data })

  return function Decorator() {
    return (
      <QueryClientProvider client={queryClient}>
        <MemoryRouter initialEntries={[`/mcp-link?request=${REQUEST}`]}>
          <McpLinkPage />
        </MemoryRouter>
      </QueryClientProvider>
    )
  }
}

const meta = {
  title: 'Pages/Integrations/McpLinkPage',
  component: McpLinkPage,
} satisfies Meta<typeof McpLinkPage>

export default meta
type Story = StoryObj<typeof meta>

export const Verified: Story = {
  render: withSeeded(linkRequest),
}

/** 未検証・本人は認定できない(参照のみ。認定ボタンは出ない)。 */
export const Unverified: Story = {
  render: withSeeded({ ...linkRequest, client_name: 'Unknown AI', verified: false, redirect_host: 'example.com' }),
}

/** 未検証・管理者(mcp_client.trust)が認定できる。「組織でこのアプリの利用を認める」ボタンが出る。 */
export const Certifiable: Story = {
  render: withSeeded({ ...linkRequest, client_name: 'Muse', verified: false, redirect_host: 'muse.example.com', can_certify: true }),
}

/** 組織が認定済み。「認定済み」バッジで、更新系スコープも選べる。 */
export const Certified: Story = {
  render: withSeeded({ ...linkRequest, client_name: 'Muse', verified: true, certified_by_org: true, redirect_host: 'muse.example.com' }),
}
