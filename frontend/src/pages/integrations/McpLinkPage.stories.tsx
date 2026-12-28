import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import type { Meta, StoryObj } from '@storybook/react-vite'
import { MemoryRouter } from 'react-router-dom'
import type { McpLinkRequest, OAuthClientState } from '../../api/types'
import { McpLinkPage } from './McpLinkPage'

const REQUEST = 'signed.jwt.value'

function clientState(overrides: Partial<OAuthClientState> = {}): OAuthClientState {
  return {
    client_id: 'client-claude',
    client_name: 'Claude',
    redirect_uris: ['https://claude.ai/api/mcp/auth_callback'],
    recorded: true,
    trusted: true,
    trust_basis: 'pre_registered',
    rule_snapshots: [],
    blocked: false,
    refresh_token_policy: 'rotate',
    is_confidential: false,
    trusted_changed_by_name: null,
    trusted_changed_at: null,
    blocked_changed_by_name: null,
    blocked_changed_at: null,
    rule_match: null,
    ...overrides,
  }
}

const linkRequest: McpLinkRequest = {
  client_name: 'Claude',
  redirect_uris: ['https://claude.ai/api/mcp/auth_callback'],
  client_state: clientState(),
  is_client_trusted: true,
  is_client_blocked: false,
  scopes: [
    { key: 'profile:self:read', label: '自分のプロフィールを閲覧する', required: true, write: false },
    { key: 'attendance:self:read', label: '自分の勤怠を閲覧する', required: false, write: false },
    { key: 'attendance:self:clock', label: '自分の打刻を行う', required: false, write: true },
    { key: 'attendance:self:update', label: '自分の日次勤怠を編集する', required: false, write: true },
    { key: 'approvals:self:read', label: '自分が承認者の申請を閲覧する', required: false, write: false },
    { key: 'approvals:self:decide', label: '自分が承認者の申請を承認・差戻し・却下する', required: false, write: true },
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

/** 信頼済み(事前登録)。更新系の操作も選べる。 */
export const Trusted: Story = {
  render: withSeeded(linkRequest),
}

/** 自動信頼ルールで信頼済み。根拠にルールの名前と日時を出す。 */
export const TrustedByRule: Story = {
  render: withSeeded({
    ...linkRequest,
    client_name: 'Muse',
    redirect_uris: ['https://agent.meta.ai/api/hatch/oauth/callback'],
    client_state: clientState({
      client_name: 'Muse',
      redirect_uris: ['https://agent.meta.ai/api/hatch/oauth/callback'],
      trust_basis: 'rule',
      rule_snapshots: [{ redirect_url: 'https://agent.meta.ai/api/hatch/oauth/callback', label: 'Muse' }],
      trusted_changed_at: '2026-12-27T08:10:00+09:00',
    }),
  }),
}

/** 未信頼。更新系は選べず、「このOAuth2クライアントを信頼する」が出る(誰でも押せる)。 */
export const Untrusted: Story = {
  render: withSeeded({
    ...linkRequest,
    client_name: 'Unknown AI',
    redirect_uris: ['https://example.com/callback'],
    client_state: clientState({ client_name: 'Unknown AI', trusted: false, trust_basis: 'none' }),
    is_client_trusted: false,
  }),
}

/** ブロック中。許可できない旨を出し、「許可する」は出さない。 */
export const Blocked: Story = {
  render: withSeeded({
    ...linkRequest,
    client_state: clientState({ blocked: true, blocked_changed_by_name: '管理者 花子', blocked_changed_at: '2026-12-28T09:00:00+09:00' }),
    is_client_trusted: false,
    is_client_blocked: true,
  }),
}
