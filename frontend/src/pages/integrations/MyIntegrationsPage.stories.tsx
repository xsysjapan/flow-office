import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import type { Meta, StoryObj } from '@storybook/react-vite'
import { userEvent, within } from 'storybook/test'
import { MemoryRouter } from 'react-router-dom'
import type { ApplicationIntegration, IntegrationScopeType, User } from '../../api/types'
import { AuthContext, type AuthContextValue } from '../../auth/AuthContext'
import { MyIntegrationsPage } from './MyIntegrationsPage'
import { SELECTABLE_SCOPES } from './integrationScopes'

const integrations: ApplicationIntegration[] = [
  {
    id: 'integration-1',
    owner_type: 'personal',
    owner_user_id: 'user-1',
    client_type: 'mcp_client',
    client_name: 'Claude Desktop',
    purpose: '月次勤怠の下書き作成',
    status: 'active',
    last_used_at: '2026-07-18T09:00:00+09:00',
    scopes: ['profile:self:read', 'attendance:self:read', 'attendance:self:draft'],
    allows_write_scopes: false,
    revoked_reason: null,
    created_at: '2026-07-01T09:00:00+09:00',
  },
  {
    id: 'integration-2',
    owner_type: 'personal',
    owner_user_id: 'user-1',
    client_type: 'api_client',
    client_name: '検証用ツール',
    purpose: null,
    status: 'disabled',
    last_used_at: null,
    scopes: ['attendance:self:read'],
    allows_write_scopes: false,
    revoked_reason: null,
    created_at: '2026-07-03T09:00:00+09:00',
  },
]

const mockUser: User = {
  id: 'user-1',
  name: '山田 太郎',
  email: 'yamada@example.com',
  department: '開発部',
  job_title: 'エンジニア',
  employment_status: 'active',
  last_login_at: null,
  effective_permissions: ['system_settings.read'],
}

const mockAuthValue: AuthContextValue = {
  user: mockUser,
  status: 'authenticated',
  login: async () => {},
  completeLogin: async () => {},
  applySession: () => {},
  logout: async () => {},
}

/** 付与できる操作(承認権限のある社員の範囲。個人トークンの許可する操作の選択肢になる) */
const GRANTABLE_SCOPES: IntegrationScopeType[] = SELECTABLE_SCOPES.map((scope) => scope.value)

function withSeeded(seeded: ApplicationIntegration[]) {
  const queryClient = new QueryClient({ defaultOptions: { queries: { staleTime: Infinity, retry: false } } })
  queryClient.setQueryData(['integrations', 'me'], seeded)
  queryClient.setQueryData(['integrations', 'grantable-scopes'], { data: GRANTABLE_SCOPES })

  return function Decorator() {
    return (
      <QueryClientProvider client={queryClient}>
        <AuthContext.Provider value={mockAuthValue}>
          <MemoryRouter>
            <MyIntegrationsPage />
          </MemoryRouter>
        </AuthContext.Provider>
      </QueryClientProvider>
    )
  }
}

const meta = {
  title: 'Pages/Integrations/MyIntegrationsPage',
  component: MyIntegrationsPage,
} satisfies Meta<typeof MyIntegrationsPage>

export default meta
type Story = StoryObj<typeof meta>

export const Default: Story = {
  render: withSeeded(integrations),
}

export const Empty: Story = {
  render: withSeeded([]),
}

/** 入口でClaudeを選んで「次へ」を押した状態(Claudeのウィザードが開く)。 */
export const ClaudeWizard: Story = {
  render: withSeeded(integrations),
  play: async ({ canvasElement }) => {
    const canvas = within(canvasElement)
    await userEvent.click(await canvas.findByLabelText('Claude'))
    await userEvent.click(canvas.getByRole('button', { name: '次へ' }))
  },
}

/** 入口で個人トークンを選んで「次へ」を押した状態(個人トークンのウィザードが開く)。 */
export const PersonalTokenWizard: Story = {
  render: withSeeded(integrations),
  play: async ({ canvasElement }) => {
    const canvas = within(canvasElement)
    await userEvent.click(await canvas.findByLabelText('自分で作ったアプリ・個人トークン'))
    await userEvent.click(canvas.getByRole('button', { name: '次へ' }))
  },
}
