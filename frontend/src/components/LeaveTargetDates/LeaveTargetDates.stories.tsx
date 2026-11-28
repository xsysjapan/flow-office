import type { Meta, StoryObj } from '@storybook/react-vite'
import { LeaveTargetDates } from './LeaveTargetDates'

const meta = {
  title: 'Components/LeaveTargetDates',
  component: LeaveTargetDates,
  tags: ['autodocs'],
} satisfies Meta<typeof LeaveTargetDates>

export default meta
type Story = StoryObj<typeof meta>

export const Period: Story = {
  args: { dates: ['2026-08-10', '2026-08-11', '2026-08-12'] },
}

export const Removable: Story = {
  args: { dates: ['2026-08-10', '2026-08-12'], onRemove: () => {} },
}

export const WithNonWorkingDate: Story = {
  args: { dates: ['2026-08-07', '2026-08-08', '2026-08-10'], nonWorkingDates: ['2026-08-08'] },
}
