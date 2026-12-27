import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import type { Meta, StoryObj } from '@storybook/react-vite'
import { MemoryRouter } from 'react-router-dom'
import type { OAuthClient } from '../../api/types'
import { OAuthClientAdminPage } from './OAuthClientAdminPage'

const clients: OAuthClient[] = [
  {
    client_id: '0190d3a2-7c1e-7b2a-9f4e-2d6a8c1b5e10',
    name: 'Claude Desktop',
    redirect_uris: ['https://claude.ai/api/mcp/auth_callback'],
    is_confidential: false,
    token_endpoint_auth_method: 'none',
    registration_type: 'pre_registered',
    is_certified: true,
    integration_count: 3,
    created_at: '2026-07-01T00:00:00+09:00',
    is_orphan: false,
  },
  {
    client_id: '0190d3a2-8e2f-7c3b-8a5f-3e7b9d2c6f21',
    name: '経費連携の自作アプリ',
    redirect_uris: ['https://expense.example.com/callback', 'http://localhost:3000/callback'],
    is_confidential: true,
    token_endpoint_auth_method: 'client_secret_basic',
    registration_type: 'pre_registered',
    is_certified: false,
    integration_count: 0,
    created_at: '2026-07-10T00:00:00+09:00',
    is_orphan: false,
  },
  {
    client_id: '0190d3a2-9f3a-7d4c-9b6a-4f8c0e3d7a32',
    name: '自動登録されたアプリ',
    redirect_uris: ['http://127.0.0.1:8080/callback'],
    is_confidential: false,
    token_endpoint_auth_method: 'none',
    registration_type: 'dynamic',
    is_certified: false,
    integration_count: 1,
    created_at: '2026-07-18T00:00:00+09:00',
    is_orphan: false,
  },
  {
    client_id: '0190d3a2-a04b-7e5d-8c7b-5a9d1f4e8b43',
    name: '削除し忘れのアプリ',
    redirect_uris: [],
    is_confidential: false,
    token_endpoint_auth_method: null,
    registration_type: 'unknown',
    is_certified: true,
    integration_count: 2,
    created_at: null,
    is_orphan: true,
  },
]

function withSeeded(data: OAuthClient[]) {
  const queryClient = new QueryClient({ defaultOptions: { queries: { staleTime: Infinity, retry: false } } })
  queryClient.setQueryData(['oauth-clients'], { data })

  return function Decorator() {
    return (
      <QueryClientProvider client={queryClient}>
        <MemoryRouter initialEntries={['/admin/oauth-clients']}>
          <OAuthClientAdminPage />
        </MemoryRouter>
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

export const Default: Story = {
  render: withSeeded(clients),
}

export const Empty: Story = {
  render: withSeeded([]),
}
