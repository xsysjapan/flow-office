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
  redirect_uris: ['https://claude.ai/api/mcp/auth_callback'],
  is_destination_trusted: false,
  scopes: [
    { key: 'profile:self:read', label: '自分のプロフィールを閲覧する', required: true, write: false },
    { key: 'attendance:self:read', label: '自分の勤怠を閲覧する', required: false, write: false },
    { key: 'attendance:self:clock', label: '自分の打刻を行う', required: false, write: true },
    { key: 'attendance:self:update', label: '自分の日次勤怠を編集する', required: false, write: true },
    { key: 'approvals:self:read', label: '自分が承認者の申請を閲覧する', required: false, write: false },
    { key: 'approvals:self:decide', label: '自分が承認者の申請を承認・差戻し・却下する', required: false, write: true },
  ],
  cancel_url: 'https://claude.ai/callback?error=access_denied&nonce=abc',
  pending_trust_request: null,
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

/** 未検証・本人は認定できない(参照のみ)。依頼できる状態なので「このアプリの利用を管理者に依頼する」ボタンが出る。 */
export const Requestable: Story = {
  render: withSeeded({ ...linkRequest, client_name: 'Unknown AI', verified: false, redirect_host: 'example.com' }),
}

/** 未検証・管理者への依頼が承認待ち。依頼ボタンの代わりに「依頼中」と申請詳細へのリンクを出す。 */
export const Requested: Story = {
  render: withSeeded({
    ...linkRequest,
    client_name: 'Muse',
    verified: false,
    redirect_host: 'muse.example.com',
    pending_trust_request: { workflow_request_id: 'wr-0001' },
  }),
}

/** 未検証・管理者(mcp_client.trust)が認定できる。「組織でこのアプリの利用を認める」ボタンが出る。 */
export const Certifiable: Story = {
  render: withSeeded({ ...linkRequest, client_name: 'Muse', verified: false, redirect_host: 'muse.example.com', can_certify: true }),
}

/** 組織が認定済み。「認定済み」バッジで、更新系スコープも選べる。 */
export const Certified: Story = {
  render: withSeeded({ ...linkRequest, client_name: 'Muse', verified: true, certified_by_org: true, redirect_host: 'muse.example.com' }),
}

/** 接続先(リダイレクトURI)が組織で認定済み。「認定済みの接続先です」を出し、認定の依頼・操作は出さない。 */
export const DestinationTrusted: Story = {
  render: withSeeded({
    ...linkRequest,
    client_name: 'Muse',
    verified: true,
    certified_by_org: false,
    can_certify: true,
    redirect_host: 'agent.meta.ai',
    redirect_uris: ['https://agent.meta.ai/api/hatch/oauth/callback'],
    is_destination_trusted: true,
  }),
}
