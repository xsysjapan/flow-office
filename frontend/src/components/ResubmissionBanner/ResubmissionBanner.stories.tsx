import type { Meta, StoryObj } from '@storybook/react-vite'
import { MemoryRouter } from 'react-router-dom'
import { ResubmissionBanner } from './ResubmissionBanner'

const meta = {
  title: 'Components/ResubmissionBanner',
  component: ResubmissionBanner,
  tags: ['autodocs'],
  decorators: [
    (Story) => (
      <MemoryRouter>
        <Story />
      </MemoryRouter>
    ),
  ],
} satisfies Meta<typeof ResubmissionBanner>

export default meta
type Story = StoryObj<typeof meta>

export const WithOriginLink: Story = {
  args: { originId: 'workflow-request-1' },
}

export const WithReturnReason: Story = {
  args: {
    originId: 'workflow-request-1',
    returned: { comment: '金額を確認してください', returnedByName: '承認者花子', returnedAt: '2026-07-02T00:00:00+09:00' },
  },
}

export const WithRejectReason: Story = {
  args: {
    originId: 'workflow-request-1',
    rejected: { reason: '金額が規程を超えています', rejectedByName: '承認者花子', rejectedAt: '2026-07-02T00:00:00+09:00' },
  },
}
