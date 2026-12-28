import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import type { Meta, StoryObj } from '@storybook/react-vite'
import { MemoryRouter } from 'react-router-dom'
import { fn, userEvent, within } from 'storybook/test'
import type { OAuthAutoTrustRule, OAuthClient, OAuthClientState, User } from '../../api/types'
import { AuthContext, type AuthContextValue } from '../../auth/AuthContext'
import { OAuthClientAdminPage } from './OAuthClientAdminPage'

function state(overrides: Partial<OAuthClientState>): OAuthClientState {
  return {
    client_id: '',
    client_name: '',
    redirect_uris: [],
    recorded: true,
    trusted: false,
    trust_basis: 'none',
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

const clients: OAuthClient[] = [
  {
    client_id: '0190d3a2-7c1e-7b2a-9f4e-2d6a8c1b5e10',
    name: 'Muse',
    redirect_uris: ['https://agent.meta.ai/api/hatch/oauth/callback'],
    is_confidential: false,
    token_endpoint_auth_method: 'none',
    registration_type: 'dynamic',
    registered_via: 'dcr',
    client_state: state({
      client_id: '0190d3a2-7c1e-7b2a-9f4e-2d6a8c1b5e10',
      client_name: 'Muse',
      redirect_uris: ['https://agent.meta.ai/api/hatch/oauth/callback'],
      trusted: true,
      trust_basis: 'rule',
      rule_snapshots: [{ redirect_url: 'https://agent.meta.ai/api/hatch/oauth/callback', label: 'Muse' }],
      refresh_token_policy: 'reuse',
      trusted_changed_at: '2026-12-27T08:10:00+09:00',
    }),
    integration_count: 3,
    created_at: '2026-12-27T00:00:00+09:00',
    is_orphan: false,
  },
  {
    client_id: '0190d3a2-8e2f-7c3b-8a5f-3e7b9d2c6f21',
    name: 'Foo',
    redirect_uris: ['https://foo.example/cb'],
    is_confidential: false,
    token_endpoint_auth_method: 'none',
    registration_type: 'dynamic',
    registered_via: 'dcr',
    client_state: state({
      client_id: '0190d3a2-8e2f-7c3b-8a5f-3e7b9d2c6f21',
      client_name: 'Foo',
      redirect_uris: ['https://foo.example/cb'],
    }),
    integration_count: 1,
    created_at: '2026-12-27T00:00:00+09:00',
    is_orphan: false,
  },
  {
    client_id: '0190d3a2-9f3a-7d4c-9b6a-4f8c0e3d7a32',
    name: 'Bar',
    redirect_uris: [],
    is_confidential: false,
    token_endpoint_auth_method: 'none',
    registration_type: 'dynamic',
    registered_via: 'dcr',
    client_state: state({
      client_id: '0190d3a2-9f3a-7d4c-9b6a-4f8c0e3d7a32',
      client_name: 'Bar',
      recorded: false,
      trust_basis: null,
      rule_match: 'matches',
    }),
    integration_count: 0,
    created_at: '2026-12-28T00:00:00+09:00',
    is_orphan: false,
  },
  {
    client_id: '0190d3a2-a04b-7e5d-8c7b-5a9d1f4e8b43',
    name: 'Claude',
    redirect_uris: ['https://claude.ai/api/mcp/auth_callback'],
    is_confidential: true,
    token_endpoint_auth_method: 'client_secret_basic',
    registration_type: 'pre_registered',
    registered_via: 'pre_registered',
    client_state: state({
      client_id: '0190d3a2-a04b-7e5d-8c7b-5a9d1f4e8b43',
      client_name: 'Claude',
      redirect_uris: ['https://claude.ai/api/mcp/auth_callback'],
      trusted: true,
      trust_basis: 'admin_registered',
      trusted_changed_by_name: '管理者 花子',
      trusted_changed_at: '2026-12-20T09:30:00+09:00',
      blocked: true,
      blocked_changed_by_name: '管理者 花子',
      blocked_changed_at: '2026-12-28T09:00:00+09:00',
      is_confidential: true,
      refresh_token_policy: 'reuse',
    }),
    integration_count: 2,
    created_at: '2026-07-01T00:00:00+09:00',
    is_orphan: false,
  },
]

const rules: OAuthAutoTrustRule[] = [
  {
    rule_id: 'rule-muse',
    redirect_url: 'https://agent.meta.ai/api/hatch/oauth/callback',
    label: 'Muse',
    initial_trusted: true,
    initial_refresh_token_policy: 'reuse',
    source: 'admin',
    created_by_user_name: '管理者 花子',
    created_at: '2026-12-27T08:10:00+09:00',
    client_count: 12,
    first_client: null,
  },
  {
    rule_id: 'rule-foo',
    redirect_url: 'https://foo.example/cb',
    label: 'Foo',
    initial_trusted: false,
    initial_refresh_token_policy: 'rotate',
    source: 'auto',
    created_by_user_name: null,
    created_at: '2026-12-27T09:00:00+09:00',
    client_count: 1,
    first_client: { client_id: 'c-foo', name: 'Fooアプリ', registered_via: 'dcr' },
  },
  {
    rule_id: 'rule-admin',
    redirect_url: 'https://admin-made.example/cb',
    label: 'Claude Enterprise',
    initial_trusted: false,
    initial_refresh_token_policy: 'rotate',
    source: 'auto',
    created_by_user_name: null,
    created_at: '2026-12-27T10:00:00+09:00',
    client_count: 1,
    first_client: { client_id: 'c-admin', name: 'Claude Enterprise(社内)', registered_via: 'admin' },
  },
  {
    rule_id: 'rule-pre',
    redirect_url: 'https://pre.example/cb',
    label: 'Pre',
    initial_trusted: false,
    initial_refresh_token_policy: 'rotate',
    source: 'auto',
    created_by_user_name: null,
    created_at: '2026-12-27T11:00:00+09:00',
    client_count: 1,
    first_client: { client_id: 'c-pre', name: '事前登録アプリ', registered_via: 'pre_registered' },
  },
  {
    rule_id: 'rule-unknown',
    redirect_url: 'https://gone.example/cb',
    label: 'Gone',
    initial_trusted: false,
    initial_refresh_token_policy: 'rotate',
    source: 'auto',
    created_by_user_name: null,
    created_at: '2026-12-27T12:00:00+09:00',
    client_count: 0,
    first_client: null,
  },
]

function authValue(permissions: string[]): AuthContextValue {
  const user: User = {
    id: 'user-1',
    name: '管理者 花子',
    email: 'admin@example.com',
    department: '情報システム部',
    job_title: '管理者',
    employment_status: 'active',
    last_login_at: null,
    effective_permissions: permissions,
  }
  return { user, status: 'authenticated', login: fn(), completeLogin: fn(), applySession: fn(), logout: fn() }
}

function withSeeded(data: OAuthClient[], ruleList: OAuthAutoTrustRule[], permissions = ['oauth_client.manage', 'oauth_client.trust']) {
  const queryClient = new QueryClient({ defaultOptions: { queries: { staleTime: Infinity, retry: false } } })
  queryClient.setQueryData(['oauth-clients'], { data })
  queryClient.setQueryData(['oauth-auto-trust-rules'], { data: ruleList })

  return function Decorator() {
    return (
      <QueryClientProvider client={queryClient}>
        <AuthContext.Provider value={authValue(permissions)}>
          <MemoryRouter initialEntries={['/admin/oauth-clients']}>
            <OAuthClientAdminPage />
          </MemoryRouter>
        </AuthContext.Provider>
      </QueryClientProvider>
    )
  }
}

const meta = {
  title: 'Pages/Admin/OAuthClientAdminPage',
  component: OAuthClientAdminPage,
} satisfies Meta<typeof OAuthClientAdminPage>

export default meta
type Story = StoryObj<typeof meta>

/** OAuth2クライアントのタブ。信頼済み・未信頼・未接続(ルールに一致)・ブロック中(機密)が並ぶ。 */
export const Default: Story = {
  render: withSeeded(clients, rules),
}

export const Empty: Story = {
  render: withSeeded([], []),
}

/** oauth_client.manage のみ: ブロックの操作は出ない。 */
export const WithoutTrustPermission: Story = {
  render: withSeeded(clients, rules, ['oauth_client.manage']),
}

/** 自動信頼ルールのタブ。 */
export const AutoTrustRules: Story = {
  render: withSeeded(clients, rules),
  play: async ({ canvasElement }) => {
    await userEvent.click(await within(canvasElement).findByRole('tab', { name: '自動信頼ルール' }))
  },
}

export const AutoTrustRulesEmpty: Story = {
  render: withSeeded(clients, []),
  play: async ({ canvasElement }) => {
    await userEvent.click(await within(canvasElement).findByRole('tab', { name: '自動信頼ルール' }))
  },
}
