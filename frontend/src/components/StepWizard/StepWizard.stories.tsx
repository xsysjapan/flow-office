import type { Meta, StoryObj } from '@storybook/react-vite'
import { fn } from 'storybook/test'
import { StepWizard } from './StepWizard'

const meta = {
  title: 'Components/StepWizard',
  component: StepWizard,
  tags: ['autodocs'],
  parameters: {
    docs: {
      description: {
        component: '1画面1ステップの手順ウィザード。戻る・次へ、最終ステップで完了ボタン。`canProceed`と`onBeforeNext`で次へを制御する。',
      },
    },
  },
  args: {
    onFinish: fn(),
  },
} satisfies Meta<typeof StepWizard>

export default meta
type Story = StoryObj<typeof meta>

const steps = [
  { title: '登録済みか確認', content: <p>管理者がコネクターを登録済みか確認します。</p> },
  { title: 'AIアプリで接続', content: <p>AIアプリで「Connect」を押します。</p> },
  { title: '許可して完了', content: <p>許可画面で「許可する」を押します。</p> },
]

export const Default: Story = {
  args: { steps },
}

export const CustomFinishLabel: Story = {
  args: { steps, finishLabel: '完了' },
}

export const CannotProceed: Story = {
  args: { steps, canProceed: () => false },
}

export const WithAsyncBeforeNext: Story = {
  args: {
    steps,
    onBeforeNext: () => new Promise<boolean>((resolve) => setTimeout(() => resolve(true), 800)),
  },
}
