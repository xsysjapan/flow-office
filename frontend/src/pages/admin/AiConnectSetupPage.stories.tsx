import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import type { Meta, StoryObj } from '@storybook/react-vite'
import { MemoryRouter } from 'react-router-dom'
import { fn } from 'storybook/test'
import type { User } from '../../api/types'
import { AuthContext, type AuthContextValue } from '../../auth/AuthContext'
import { AiConnectSetupPage } from './AiConnectSetupPage'

const mockUser: User = {
  id: 'user-1',
  name: '山田 太郎',
  email: 'yamada@example.com',
  department: '情報システム部',
  job_title: '管理者',
  employment_status: 'active',
  last_login_at: null,
  effective_features: ['administration.settings'],
  effective_permissions: ['system_settings.read', 'mcp_client.manage'],
}

const mockAuthValue: AuthContextValue = {
  user: mockUser,
  status: 'authenticated',
  login: fn(),
  completeLogin: fn(),
  applySession: fn(),
  logout: fn(),
}

const noPermissionAuthValue: AuthContextValue = {
  ...mockAuthValue,
  user: { ...mockUser, effective_features: [], effective_permissions: [] },
}

/** 認証・ルーティングとともに描画する。実APIは呼ばない。 */
function withState(auth: AuthContextValue) {
  const queryClient = new QueryClient({ defaultOptions: { queries: { staleTime: Infinity, retry: false } } })

  return function Decorator() {
    return (
      <QueryClientProvider client={queryClient}>
        <AuthContext.Provider value={auth}>
          <MemoryRouter initialEntries={['/admin/ai-connect']}>
            <AiConnectSetupPage />
          </MemoryRouter>
        </AuthContext.Provider>
      </QueryClientProvider>
    )
  }
}

const meta = {
  title: 'Pages/Admin/AiConnectSetupPage',
  component: AiConnectSetupPage,
  tags: ['autodocs'],
} satisfies Meta<typeof AiConnectSetupPage>

export default meta
type Story = StoryObj<typeof meta>

/** 接続用URLと手順だけ。「信頼の管理はOAuth2クライアント画面で行います」のリンクが出る。 */
export const Default: Story = {
  render: withState({ ...mockAuthValue, user: { ...mockUser, effective_permissions: ['system_settings.read', 'mcp_client.manage'] } }),
}

/** system_settings.read のみ: OAuth2クライアント画面を開く権限が無いので、リンクにしない。 */
export const WithoutOAuthClientPermission: Story = {
  render: withState({ ...mockAuthValue, user: { ...mockUser, effective_permissions: ['system_settings.read'] } }),
}

export const NoPermission: Story = {
  render: withState(noPermissionAuthValue),
}
