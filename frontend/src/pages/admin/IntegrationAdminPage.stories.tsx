import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import type { Meta, StoryObj } from '@storybook/react-vite'
import { MemoryRouter } from 'react-router-dom'
import type { AdminIntegration } from '../../api/types'
import { IntegrationAdminPage } from './IntegrationAdminPage'

const integrations: AdminIntegration[] = [
  {
    id: 'integration-1',
    owner_type: 'personal',
    owner_user_id: 'user-1',
    client_type: 'mcp_client',
    client_name: 'Claude Desktop',
    purpose: null,
    status: 'active',
    revoked_reason: null,
    last_used_at: '2026-07-18T00:00:00+09:00',
    scopes: ['attendance:self:read', 'leave:self:read'],
    allows_write_scopes: false,
    created_at: '2026-07-01T00:00:00+09:00',
    owner: { id: 'user-1', name: '田中 花子', employee_number: 'E001' },
  },
  {
    id: 'integration-2',
    owner_type: 'organization',
    owner_user_id: null,
    client_type: 'api_client',
    client_name: '経費連携API',
    purpose: null,
    status: 'disabled',
    revoked_reason: null,
    last_used_at: null,
    scopes: [],
    allows_write_scopes: true,
    created_at: '2026-07-10T00:00:00+09:00',
    owner: null,
  },
]

function withSeeded(data: AdminIntegration[]) {
  const queryClient = new QueryClient({ defaultOptions: { queries: { staleTime: Infinity, retry: false } } })
  queryClient.setQueryData(['integrations', 'admin', { page: 1 }], {
    data,
    meta: { current_page: 1, last_page: 1, total: data.length },
    links: { next: null, prev: null },
  })

  return function Decorator() {
    return (
      <QueryClientProvider client={queryClient}>
        <MemoryRouter initialEntries={['/admin/integrations']}>
          <IntegrationAdminPage />
        </MemoryRouter>
      </QueryClientProvider>
    )
  }
}

const meta = {
  title: 'Pages/Admin/IntegrationAdminPage',
  component: IntegrationAdminPage,
} satisfies Meta<typeof IntegrationAdminPage>

export default meta
type Story = StoryObj<typeof meta>

export const Default: Story = {
  render: withSeeded(integrations),
}

export const Empty: Story = {
  render: withSeeded([]),
}
