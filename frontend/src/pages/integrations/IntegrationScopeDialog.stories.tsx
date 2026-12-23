import type { ReactNode } from 'react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import type { Meta, StoryObj } from '@storybook/react-vite'
import { fn } from 'storybook/test'
import type { ApplicationIntegration } from '../../api/types'
import { IntegrationScopeDialog } from './IntegrationScopeDialog'

const personalIntegration: ApplicationIntegration = {
  id: 'integration-3',
  owner_type: 'personal',
  owner_user_id: 'user-1',
  client_type: 'api_client',
  client_name: '自作アプリ',
  purpose: null,
  status: 'active',
  last_used_at: null,
  scopes: ['profile:self:read', 'attendance:self:read', 'attendance:self:draft'],
  allows_write_scopes: true,
  revoked_reason: null,
  created_at: '2026-07-02T09:00:00+09:00',
}

const unverifiedIntegration: ApplicationIntegration = {
  id: 'integration-1',
  owner_type: 'personal',
  owner_user_id: 'user-1',
  client_type: 'mcp_client',
  client_name: 'Claude Desktop',
  purpose: '月次勤怠の下書き作成',
  status: 'active',
  last_used_at: '2026-07-18T09:00:00+09:00',
  scopes: ['profile:self:read', 'attendance:self:read', 'attendance:self:clock'],
  allows_write_scopes: false,
  revoked_reason: null,
  created_at: '2026-07-01T09:00:00+09:00',
}

const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })

function withClient(Story: () => ReactNode) {
  return <QueryClientProvider client={queryClient}>{Story()}</QueryClientProvider>
}

const meta = {
  title: 'Pages/Integrations/IntegrationScopeDialog',
  component: IntegrationScopeDialog,
  args: {
    onClose: fn(),
  },
  decorators: [withClient],
} satisfies Meta<typeof IntegrationScopeDialog>

export default meta
type Story = StoryObj<typeof meta>

/** 更新系を新たに選べる(個人トークン) */
export const WriteScopesSelectable: Story = {
  args: {
    integration: personalIntegration,
  },
}

/** 未検証のMCP連携。更新系は新たに選べず、許可済みの打刻だけ外せる */
export const WriteScopesDisabled: Story = {
  args: {
    integration: unverifiedIntegration,
  },
}
