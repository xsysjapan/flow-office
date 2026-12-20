import type { Meta, StoryObj } from '@storybook/react-vite'
import { InputSourceBadge } from './InputSourceBadge'

const meta = {
  title: 'Components/InputSourceBadge',
  component: InputSourceBadge,
  tags: ['autodocs'],
  parameters: {
    docs: {
      description: {
        component: '打刻の入力元(Web・AI連携・API連携・端末・不明)を示す小さいバッジ。ラベルは`lib/inputSource.ts`で作って渡す。',
      },
    },
  },
} satisfies Meta<typeof InputSourceBadge>

export default meta
type Story = StoryObj<typeof meta>

export const Web: Story = {
  args: { label: 'Web' },
}

export const AiIntegration: Story = {
  args: { label: 'AI連携' },
}

export const ApiIntegration: Story = {
  args: { label: 'API連携' },
}

export const Device: Story = {
  args: { label: 'NFCリーダー' },
}

export const Unknown: Story = {
  args: { label: '不明' },
}
