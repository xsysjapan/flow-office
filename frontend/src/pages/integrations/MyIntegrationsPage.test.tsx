import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ApiError } from '../../api/client'
import * as integrationsApi from '../../api/integrations'
import type { ApplicationIntegration } from '../../api/types'
import { notify } from '../../lib/notify'
import { MyIntegrationsPage } from './MyIntegrationsPage'

vi.mock('../../lib/notify', () => ({ notify: { success: vi.fn() } }))

const integrations: ApplicationIntegration[] = [
  {
    id: 'integration-1',
    owner_type: 'personal',
    owner_user_id: 'user-1',
    client_type: 'mcp_client',
    client_name: 'Claude Desktop',
    purpose: '月次勤怠の下書き作成',
    status: 'active',
    last_used_at: '2026-07-18T09:00:00+09:00',
    scopes: ['profile:self:read', 'attendance:self:read'],
    created_at: '2026-07-01T09:00:00+09:00',
  },
  {
    id: 'integration-2',
    owner_type: 'personal',
    owner_user_id: 'user-1',
    client_type: 'api_client',
    client_name: '旧連携',
    purpose: null,
    status: 'revoked',
    last_used_at: null,
    scopes: ['profile:self:read'],
    created_at: '2026-06-01T09:00:00+09:00',
  },
  {
    id: 'integration-3',
    owner_type: 'personal',
    owner_user_id: 'user-1',
    client_type: 'api_client',
    client_name: '自作アプリ',
    purpose: null,
    status: 'active',
    last_used_at: null,
    scopes: ['profile:self:read', 'attendance:self:read'],
    created_at: '2026-07-02T09:00:00+09:00',
  },
]

function renderPage() {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  vi.spyOn(integrationsApi, 'fetchMyIntegrations').mockResolvedValue(integrations)

  return render(
    <QueryClientProvider client={queryClient}>
      <MyIntegrationsPage />
    </QueryClientProvider>,
  )
}

describe('MyIntegrationsPage', () => {
  beforeEach(() => {
    vi.mocked(notify.success).mockClear()
  })

  it('lists integrations with type and status', async () => {
    renderPage()

    expect(await screen.findByText('Claude Desktop')).toBeInTheDocument()
    expect(screen.getByText('旧連携')).toBeInTheDocument()
    expect(screen.getAllByText('有効')).toHaveLength(2)
    expect(screen.getByText('停止済み')).toBeInTheDocument()
  })

  it('only offers the reissue/stop menu for active integrations', async () => {
    renderPage()

    await screen.findByText('Claude Desktop')

    expect(screen.getAllByRole('button', { name: /の操作$/ })).toHaveLength(2)
    expect(screen.queryByRole('button', { name: '旧連携の操作' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'トークン再発行' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: '停止する' })).not.toBeInTheDocument()
  })

  it('shows mcp_client rows as MCP連携 without a reissue menu item, but still allows stopping', async () => {
    const user = userEvent.setup()
    renderPage()

    await screen.findByText('Claude Desktop')
    expect(screen.getByText('MCP連携')).toBeInTheDocument()

    await user.click(screen.getByRole('button', { name: 'Claude Desktopの操作' }))
    expect(await screen.findByRole('menuitem', { name: '停止する' })).toBeInTheDocument()
    expect(screen.queryByRole('menuitem', { name: 'トークン再発行' })).not.toBeInTheDocument()
  })

  it('toggles every selectable scope with すべて選択 in the registration form', async () => {
    const user = userEvent.setup()
    renderPage()

    await screen.findByText('Claude Desktop')
    await user.click(screen.getByRole('button', { name: '新規登録' }))
    const selectAll = screen.getByLabelText('すべて選択')
    const scopeLabels = [
      '自分の勤怠を閲覧する',
      '自分の打刻を行う',
      '自分の月次勤怠下書きを作成・編集する',
      '自分の日次勤怠を編集する',
      '自分の月次勤怠下書きを検証する',
      '自分の月次勤怠を提出する',
      '自分の有給・特別休暇を閲覧する',
      '自分の有給・特別休暇を申請する',
      '自分の勤務予定を閲覧する',
      '承認者候補(氏名・所属)を検索する',
      '作業報告書を取り込む',
    ]

    await user.click(selectAll)
    for (const label of scopeLabels) {
      expect(screen.getByLabelText(label)).toBeChecked()
    }

    await user.click(selectAll)
    for (const label of scopeLabels) {
      expect(screen.getByLabelText(label)).not.toBeChecked()
    }
  })

  it('does not offer mcp_client as a manual registration type', async () => {
    const user = userEvent.setup()
    renderPage()

    await screen.findByText('Claude Desktop')
    await user.click(screen.getByRole('button', { name: '新規登録' }))

    const typeSelect = screen.getByLabelText('種別')
    const optionLabels = within(typeSelect).getAllByRole('option').map((option) => option.textContent)
    expect(optionLabels).toEqual(['APIクライアント', 'AIアプリケーション', '外部アプリケーション'])
    expect(optionLabels).not.toContain('MCPクライアント(Claude等)')
    expect(within(typeSelect).queryByRole('option', { name: 'MCPクライアント(Claude等)' })).not.toBeInTheDocument()
    expect(typeSelect).toHaveValue('api_client')
  })

  it('registers a new integration and displays the issued token once', async () => {
    const user = userEvent.setup()
    vi.spyOn(integrationsApi, 'registerIntegration').mockResolvedValue({
      integration: integrations[0],
      token: 'plain-text-token-xyz',
    })
    renderPage()

    await screen.findByText('Claude Desktop')
    await user.click(screen.getByRole('button', { name: '新規登録' }))
    await user.type(screen.getByLabelText('名称'), 'Claude Code')
    await user.click(screen.getByLabelText('自分の勤怠を閲覧する'))
    await user.click(screen.getByRole('button', { name: '登録する' }))

    expect(await screen.findByText('plain-text-token-xyz')).toBeInTheDocument()
    await vi.waitFor(() => {
      expect(notify.success).toHaveBeenCalledWith('Claude Codeを登録しました')
    })
  })

  it('confirms before reissuing the token and shows a toast without replacing the issued token display', async () => {
    const user = userEvent.setup()
    const reissueSpy = vi.spyOn(integrationsApi, 'reissueIntegrationToken').mockResolvedValue({
      integration: integrations[2],
      token: 'reissued-token-abc',
    })
    renderPage()

    await screen.findByText('自作アプリ')
    await user.click(screen.getByRole('button', { name: '自作アプリの操作' }))
    await user.click(await screen.findByRole('menuitem', { name: 'トークン再発行' }))

    const dialog = await screen.findByRole('dialog')
    expect(within(dialog).getByText('トークンを再発行しますか?')).toBeInTheDocument()
    expect(within(dialog).getByText('再発行すると今のトークンは使えなくなります。')).toBeInTheDocument()
    expect(reissueSpy).not.toHaveBeenCalled()

    await user.click(within(dialog).getByRole('button', { name: '再発行する' }))

    expect(reissueSpy).toHaveBeenCalledWith('integration-3')
    expect(await screen.findByText('reissued-token-abc')).toBeInTheDocument()
    await vi.waitFor(() => {
      expect(notify.success).toHaveBeenCalledWith('トークンを再発行しました')
    })
  })

  it('opens a confirmation dialog from the menu before stopping an integration and shows a toast', async () => {
    const user = userEvent.setup()
    const revokeSpy = vi.spyOn(integrationsApi, 'revokeIntegration').mockResolvedValue(integrations[0])
    renderPage()

    await screen.findByText('Claude Desktop')
    await user.click(screen.getByRole('button', { name: 'Claude Desktopの操作' }))
    await user.click(await screen.findByRole('menuitem', { name: '停止する' }))

    const dialog = await screen.findByRole('dialog')
    expect(within(dialog).getByText('連携を停止しますか?')).toBeInTheDocument()
    expect(revokeSpy).not.toHaveBeenCalled()

    await user.click(within(dialog).getByRole('button', { name: '停止する' }))

    expect(revokeSpy).toHaveBeenCalledWith('integration-1')
    await vi.waitFor(() => {
      expect(notify.success).toHaveBeenCalledWith('Claude Desktopを停止しました')
    })
  })

  it('shows each 422 field error once under its field and the rest in the summary', async () => {
    const user = userEvent.setup()
    const errors = {
      client_type: ['種別のエラー'],
      client_name: ['名称のエラー'],
      purpose: ['用途のエラー'],
      scopes: ['許可する操作のエラー'],
      'scopes.0': ['許可する操作の0番のエラー'],
      unknown_key: ['未知のキーのエラー'],
    }
    vi.spyOn(integrationsApi, 'registerIntegration').mockRejectedValue(new ApiError(422, '最初のエラーの文', errors))
    renderPage()

    await screen.findByText('Claude Desktop')
    await user.click(screen.getByRole('button', { name: '新規登録' }))
    await user.type(screen.getByLabelText('名称'), 'Claude Code')
    await user.click(screen.getByLabelText('自分の勤怠を閲覧する'))
    await user.click(screen.getByRole('button', { name: '登録する' }))

    expect(await screen.findByText('入力内容を確認してください。')).toBeInTheDocument()
    for (const messages of Object.values(errors)) {
      expect(screen.getAllByText(messages[0])).toHaveLength(1)
    }
    expect(screen.getByLabelText('名称')).toHaveAccessibleDescription('名称のエラー')
    expect(screen.queryByText('最初のエラーの文')).not.toBeInTheDocument()
  })
})
