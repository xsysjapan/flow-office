import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import type { Meta, StoryObj } from '@storybook/react-vite'
import { fn } from 'storybook/test'
import type { OAuthClientState } from '../../api/types'
import { RefreshPolicyDialog, TrustOAuthClientDialog, UntrustOAuthClientDialog } from './OAuthClientTrustDialogs'

const state: OAuthClientState = {
  client_id: 'client-1',
  client_name: 'Muse',
  redirect_uris: ['https://agent.meta.ai/api/hatch/oauth/callback'],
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
}

const meta = {
  title: 'Components/OAuthClientTrustDialogs',
  component: TrustOAuthClientDialog,
  decorators: [
    (Story) => (
      <QueryClientProvider client={new QueryClient()}>
        <Story />
      </QueryClientProvider>
    ),
  ],
  args: { state, onClose: fn() },
} satisfies Meta<typeof TrustOAuthClientDialog>

export default meta
type Story = StoryObj<typeof meta>

/** 信頼する確認。「この設定は、このOAuth2クライアントを使う全員に適用されます。」を出す。 */
export const Trust: Story = {}

export const Untrust: Story = {
  render: (args) => <UntrustOAuthClientDialog {...args} state={{ ...state, trusted: true }} />,
}

/** リフレッシュトークンの更新方式。「固定」を選ぶと警告が出る。 */
export const RefreshPolicy: Story = {
  render: (args) => <RefreshPolicyDialog {...args} />,
}
