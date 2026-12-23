import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import type { Meta, StoryObj } from '@storybook/react-vite'
import type { AuthenticationKey } from '../../api/types'
import { AuthenticationKeysPanel } from './AuthenticationKeysPanel'

const keys: AuthenticationKey[] = [
  {
    id: 'auth-key-1',
    user_id: '11111111-1111-1111-1111-111111111111',
    key_type: 'nfc_uid',
    display_name: '本社ICカード',
    status: 'active',
    valid_from: null,
    valid_until: null,
    registered_by_user_id: '11111111-1111-1111-1111-111111111111',
    registered_at: '2026-07-01T09:00:00+09:00',
    disabled_at: null,
  },
]

const disabledKey: AuthenticationKey = {
  ...keys[0],
  id: 'auth-key-2',
  display_name: '退職者の旧ICカード',
  status: 'disabled',
  disabled_at: '2026-12-20T10:00:00+09:00',
}

function withSeeded(seeded: AuthenticationKey[] = keys) {
  const queryClient = new QueryClient({ defaultOptions: { queries: { staleTime: Infinity, retry: false } } })
  queryClient.setQueryData(['authentication-keys', '11111111-1111-1111-1111-111111111111'], seeded)

  return function Decorator() {
    return (
      <QueryClientProvider client={queryClient}>
        <AuthenticationKeysPanel userId="11111111-1111-1111-1111-111111111111" />
      </QueryClientProvider>
    )
  }
}

const meta = {
  title: 'Components/AuthenticationKeysPanel',
  component: AuthenticationKeysPanel,
} satisfies Meta<typeof AuthenticationKeysPanel>

export default meta
type Story = StoryObj<typeof meta>

export const Default: Story = {
  args: { userId: '11111111-1111-1111-1111-111111111111' },
  render: withSeeded(),
}

export const WithDisabledKey: Story = {
  args: { userId: '11111111-1111-1111-1111-111111111111' },
  render: withSeeded([keys[0], disabledKey]),
}
