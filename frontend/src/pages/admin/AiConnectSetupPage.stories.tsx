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
  effective_permissions: ['system_settings.read'],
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

const meta = {
  title: 'Pages/Admin/AiConnectSetupPage',
  component: AiConnectSetupPage,
  tags: ['autodocs'],
  decorators: [
    (Story) => (
      <AuthContext.Provider value={mockAuthValue}>
        <MemoryRouter initialEntries={['/admin/ai-connect']}>
          <Story />
        </MemoryRouter>
      </AuthContext.Provider>
    ),
  ],
} satisfies Meta<typeof AiConnectSetupPage>

export default meta
type Story = StoryObj<typeof meta>

export const Default: Story = {}

export const NoPermission: Story = {
  decorators: [
    (Story) => (
      <AuthContext.Provider value={noPermissionAuthValue}>
        <MemoryRouter initialEntries={['/admin/ai-connect']}>
          <Story />
        </MemoryRouter>
      </AuthContext.Provider>
    ),
  ],
}
