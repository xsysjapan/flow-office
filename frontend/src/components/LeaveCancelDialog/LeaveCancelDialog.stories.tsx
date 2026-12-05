import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import type { Meta, StoryObj } from '@storybook/react-vite'
import { fn } from 'storybook/test'
import { LeaveCancelDialog } from './LeaveCancelDialog'

const queryClient = new QueryClient({ defaultOptions: { queries: { staleTime: Infinity, retry: false } } })

const meta = {
  title: 'Components/LeaveCancelDialog',
  component: LeaveCancelDialog,
  decorators: [
    (Story) => (
      <QueryClientProvider client={queryClient}>
        <Story />
      </QueryClientProvider>
    ),
  ],
  args: {
    kind: 'paid',
    requestId: 'request-1',
    periodLabel: '2026-08-10〜2026-08-12(3日)',
    leaveName: '有給休暇',
    open: true,
    onOpenChange: fn(),
    onDone: fn(),
  },
} satisfies Meta<typeof LeaveCancelDialog>

export default meta
type Story = StoryObj<typeof meta>

/** 承認不要の設定の承認済みの休暇: 直接の取消の確認。 */
export const DirectCancel: Story = { args: { mode: 'cancel' } }

/** 承認が必要な設定の承認済みの休暇: 承認者を選んで取消を申請する。 */
export const RequestCancellation: Story = { args: { mode: 'request' } }

/** 申請中の休暇の取り下げ(申請全体)。 */
export const Withdraw: Story = { args: { mode: 'withdraw', periodLabel: undefined } }
