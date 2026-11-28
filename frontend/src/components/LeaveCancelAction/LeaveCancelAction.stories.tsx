import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import type { Meta, StoryObj } from '@storybook/react-vite'
import { MemoryRouter } from 'react-router-dom'
import { LeaveCancelAction } from './LeaveCancelAction'

const queryClient = new QueryClient({ defaultOptions: { queries: { staleTime: Infinity, retry: false } } })

const meta = {
  title: 'Components/LeaveCancelAction',
  component: LeaveCancelAction,
  decorators: [
    (Story) => (
      <QueryClientProvider client={queryClient}>
        <MemoryRouter>
          <Story />
        </MemoryRouter>
      </QueryClientProvider>
    ),
  ],
  args: {
    kind: 'paid',
    requestId: 'request-1',
    periodLabel: '2026-08-10',
    leaveName: '有給休暇',
    approvalRequired: false,
    cancellation: null,
  },
} satisfies Meta<typeof LeaveCancelAction>

export default meta
type Story = StoryObj<typeof meta>

export const DirectCancel: Story = {}

export const RequestCancellation: Story = { args: { approvalRequired: true } }

export const CancellationPending: Story = {
  args: { approvalRequired: true, cancellation: { workflow_request_id: 'cancel-wf-1', status: 'submitted' } },
}
