import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import type { Meta, StoryObj } from '@storybook/react-vite'
import { MemoryRouter } from 'react-router-dom'
import { fn } from 'storybook/test'
import type { CertifiedMcpClient, McpDestination, User } from '../../api/types'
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
  effective_permissions: ['system_settings.read', 'mcp_client.trust'],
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

const certifiedClients: CertifiedMcpClient[] = [
  {
    client_id: '0b1f6c1e-6a3e-4c8e-9d52-2f1a7c3b9e10',
    client_name: 'Muse',
    redirect_host: 'muse.example.com',
    trusted_by_user_id: 'user-1',
    trusted_by_user_name: '山田 太郎',
    trusted_at: '2026-12-20T09:30:00+09:00',
  },
]

const destinations: McpDestination[] = [
  {
    destination_id: 'dest-muse',
    redirect_uri: 'https://agent.meta.ai/api/hatch/oauth/callback',
    label: 'Muse',
    refresh_token_policy: 'reuse',
    trusted_by_user_id: 'user-1',
    trusted_by_user_name: '山田 太郎',
    trusted_at: '2026-12-27T09:30:00+09:00',
  },
  {
    destination_id: 'dest-claude',
    redirect_uri: 'https://claude.ai/api/mcp/auth_callback',
    label: 'Claude',
    refresh_token_policy: 'rotate',
    trusted_by_user_id: 'user-1',
    trusted_by_user_name: '山田 太郎',
    trusted_at: '2026-12-20T09:30:00+09:00',
  },
]

/** 認定アプリ・認定した接続先の一覧のキャッシュを仕込んだ状態で、認証・ルーティングとともに描画する。実APIは呼ばない。 */
function withState(auth: AuthContextValue, certified: CertifiedMcpClient[], destinationList: McpDestination[] = []) {
  const queryClient = new QueryClient({ defaultOptions: { queries: { staleTime: Infinity, retry: false } } })
  queryClient.setQueryData(['mcp-clients', 'certified'], { data: certified })
  queryClient.setQueryData(['mcp-destinations'], { data: destinationList })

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

export const Default: Story = {
  render: withState(mockAuthValue, []),
}

export const WithCertifiedApps: Story = {
  render: withState(mockAuthValue, certifiedClients),
}

/** 認定した接続先(入れ替えなしと入れ替える)と、従来の個別認定アプリが並ぶ。 */
export const WithCertifiedDestinations: Story = {
  render: withState(mockAuthValue, certifiedClients, destinations),
}

/** system_settings.read のみ: 接続用URL・登録手順は見えるが、認定アプリのセクションは出ない。 */
export const WithoutTrustPermission: Story = {
  render: withState({ ...mockAuthValue, user: { ...mockUser, effective_permissions: ['system_settings.read'] } }, []),
}

export const NoPermission: Story = {
  render: withState(noPermissionAuthValue, []),
}
