import type { Meta, StoryObj } from '@storybook/react-vite'
import { CopyableValue } from './CopyableValue'

const meta = {
  title: 'Components/CopyableValue',
  component: CopyableValue,
  tags: ['autodocs'],
  parameters: {
    docs: {
      description: {
        component: 'コピーできる値(接続用URLなど)を表示し、コピーボタンで複製する。コピーできないときは値を選択状態にして案内する。',
      },
    },
  },
} satisfies Meta<typeof CopyableValue>

export default meta
type Story = StoryObj<typeof meta>

export const Default: Story = {
  args: { label: '接続用URL', value: 'https://example.com/flow-office/mcp' },
}

export const Multiline: Story = {
  args: {
    label: 'Museに送る依頼文',
    value:
      'flow-officeのCustom Connectorを作成してください。Remote MCP endpoint: https://example.com/flow-office/mcp、Transport: Streamable HTTP、Authentication: OAuth 2.1 Authorization Code + PKCE。',
    multiline: true,
  },
}
