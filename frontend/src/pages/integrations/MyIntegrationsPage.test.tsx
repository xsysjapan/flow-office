import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ApiError } from '../../api/client'
import * as integrationsApi from '../../api/integrations'
import type { ApplicationIntegration, User } from '../../api/types'
import { AuthContext, type AuthContextValue } from '../../auth/AuthContext'
import { notify } from '../../lib/notify'
import { getMcpEndpointUrl } from '../../lib/mcpEndpoint'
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
    allows_write_scopes: false,
    revoked_reason: null,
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
    allows_write_scopes: false,
    revoked_reason: null,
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
    allows_write_scopes: false,
    revoked_reason: null,
    created_at: '2026-07-02T09:00:00+09:00',
  },
]

const mockUser: User = {
  id: 'user-1',
  name: '山田 太郎',
  email: 'yamada@example.com',
  department: '開発部',
  job_title: 'エンジニア',
  employment_status: 'active',
  last_login_at: null,
}

function authValue(permissions: string[] = []): AuthContextValue {
  return {
    user: { ...mockUser, effective_permissions: permissions },
    status: 'authenticated',
    login: vi.fn(),
    completeLogin: vi.fn(),
    applySession: vi.fn(),
    logout: vi.fn(),
  }
}

function renderPage(permissions: string[] = [], list: ApplicationIntegration[] = integrations) {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  vi.spyOn(integrationsApi, 'fetchMyIntegrations').mockResolvedValue(list)

  return render(
    <QueryClientProvider client={queryClient}>
      <AuthContext.Provider value={authValue(permissions)}>
        <MemoryRouter>
          <MyIntegrationsPage />
        </MemoryRouter>
      </AuthContext.Provider>
    </QueryClientProvider>,
  )
}

/** 「連携を始める」で入口を選び「次へ」を押して、ウィザードのダイアログを開く。 */
async function openWizard(user: ReturnType<typeof userEvent.setup>, entryLabel: string) {
  await screen.findByRole('radiogroup', { name: '連携するアプリ' })
  await user.click(screen.getByLabelText(entryLabel))
  await user.click(screen.getByRole('button', { name: '次へ' }))
  return await screen.findByRole('dialog')
}

/** ウィザードの「閉じる」(完了ボタン)。DialogContentの右上の閉じるボタンより前にDOMがあるので先頭を使う。 */
function wizardFinishButton(dialog: HTMLElement) {
  return within(dialog).getAllByRole('button', { name: '閉じる' })[0]
}

/** 個人トークンのウィザードで、名称と許可する操作を入れて手順3まで進める。 */
async function fillPersonalTokenStepsUntilConfirm(user: ReturnType<typeof userEvent.setup>, dialog: HTMLElement) {
  await user.type(within(dialog).getByLabelText('名称'), 'Claude Code')
  await user.click(within(dialog).getByRole('button', { name: '次へ' }))
  await user.click(within(dialog).getByLabelText('自分の勤怠を閲覧する'))
  await user.click(within(dialog).getByRole('button', { name: '次へ' }))
}

describe('MyIntegrationsPage', () => {
  beforeEach(() => {
    vi.mocked(notify.success).mockClear()
  })

  it('lists integrations with type, status and connection date', async () => {
    renderPage()

    expect(await screen.findByText('Claude Desktop')).toBeInTheDocument()
    expect(screen.getByText('旧連携')).toBeInTheDocument()
    expect(screen.getAllByText('有効')).toHaveLength(2)
    expect(screen.getByText('停止済み')).toBeInTheDocument()
    expect(screen.getByRole('columnheader', { name: '接続日' })).toBeInTheDocument()
    expect(screen.getByText(new Date('2026-07-01T09:00:00+09:00').toLocaleDateString('ja-JP'))).toBeInTheDocument()
  })

  it('shows the reason note only under revoked rows with a known reason', async () => {
    const reasonMessages: Array<[string, string]> = [
      ['user', '停止しました。'],
      ['admin', '管理者が停止しました。'],
      ['account_inactive', 'アカウントが無効になったため停止しました。'],
      ['mcp_token_revoked', '接続が無効になりました。AIアプリから接続し直すと再び使えます。'],
      ['replaced', '新しい接続に置き換えられました。'],
      ['unlinked', '接続が完了しなかったため停止しました。'],
      ['revoke_all', '一括停止されました。'],
    ]
    const base = integrations[1]
    const list: ApplicationIntegration[] = [
      ...reasonMessages.map(([reason]) => ({ ...base, id: `revoked-${reason}`, client_name: `失効-${reason}`, revoked_reason: reason })),
      { ...base, id: 'revoked-null', client_name: '理由なし', revoked_reason: null },
      { ...base, id: 'revoked-unknown', client_name: '未知の理由', revoked_reason: 'future_reason' },
      { ...integrations[0], id: 'active-with-reason', client_name: '有効な連携', revoked_reason: 'user' },
    ]
    renderPage([], list)

    await screen.findByText('失効-user')
    const rowOf = (name: string) => screen.getByText(name).closest('tr') as HTMLElement

    for (const [reason, message] of reasonMessages) {
      expect(within(rowOf(`失効-${reason}`)).getByText(message)).toBeInTheDocument()
    }
    for (const name of ['理由なし', '未知の理由', '有効な連携']) {
      expect(within(rowOf(name)).queryByText(/停止しました|接続が|置き換えられました|一括停止/)).not.toBeInTheDocument()
    }
  })

  it('shows the API・MCP連携 title and the two sections', async () => {
    renderPage()

    expect(await screen.findByText('連携を始める')).toBeInTheDocument()
    expect(screen.getByText('API・MCP連携')).toBeInTheDocument()
    expect(screen.getByText('連携中のアプリ')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: '新規登録' })).not.toBeInTheDocument()
  })

  it('disables 次へ until an entry is selected, then opens the wizard for it', async () => {
    const user = userEvent.setup()
    renderPage()

    await screen.findByText('Claude Desktop')
    const next = screen.getByRole('button', { name: '次へ' })
    expect(next).toBeDisabled()

    await user.click(screen.getByLabelText('ChatGPT'))
    expect(next).toBeEnabled()
    await user.click(next)

    const dialog = await screen.findByRole('dialog')
    expect(within(dialog).getByText('ChatGPTと連携する')).toBeInTheDocument()
    expect(within(dialog).getByText('ステップ 1/3: 会社でコネクターが登録済みか確認')).toBeInTheDocument()
  })

  it('shows the Claude wizard with 3 steps and the notice', async () => {
    const user = userEvent.setup()
    renderPage()

    const dialog = await openWizard(user, 'Claude')
    expect(within(dialog).getByText('画面名・ボタン名は各社の更新で異なる場合があります(実機未確認)')).toBeInTheDocument()
    expect(within(dialog).getByText('ステップ 1/3: 会社でコネクターが登録済みか確認')).toBeInTheDocument()

    await user.click(within(dialog).getByRole('button', { name: '次へ' }))
    expect(within(dialog).getByText('ステップ 2/3: Claudeで接続する')).toBeInTheDocument()
    await user.click(within(dialog).getByRole('button', { name: '次へ' }))
    expect(within(dialog).getByText('ステップ 3/3: 許可して完了')).toBeInTheDocument()
    expect(wizardFinishButton(dialog)).toBeEnabled()
  })

  it('shows the 管理者 settings link on the Claude wizard for users with system_settings.read', async () => {
    const user = userEvent.setup()
    renderPage(['system_settings.read'])

    const dialog = await openWizard(user, 'Claude')
    expect(within(dialog).getByRole('link', { name: 'AI連携の設定を開く' })).toHaveAttribute('href', '/admin/ai-connect')
  })

  it('hides the 管理者 settings link for users without system_settings.read', async () => {
    const user = userEvent.setup()
    renderPage([])

    const dialog = await openWizard(user, 'Claude')
    expect(within(dialog).queryByRole('link', { name: 'AI連携の設定を開く' })).not.toBeInTheDocument()
  })

  it('shows the connection URL in the request text step (no URL-only step) for Muse', async () => {
    const user = userEvent.setup()
    renderPage()

    const dialog = await openWizard(user, 'Muse(実験的)')
    expect(within(dialog).getByText('ステップ 1/2: Museに依頼する')).toBeInTheDocument()
    expect(within(dialog).queryByText('ステップ 1/2: 接続用URLをコピー')).not.toBeInTheDocument()
    const mcpUrl = getMcpEndpointUrl()
    expect(within(dialog).queryByRole('group', { name: '接続用URL' })).not.toBeInTheDocument()
    expect(within(dialog).getByRole('group', { name: 'Museに送る依頼文' })).toHaveTextContent(`Remote MCP endpoint: ${mcpUrl}`)

    await user.click(within(dialog).getByRole('button', { name: '次へ' }))
    expect(within(dialog).getByText('ステップ 2/2: 許可して完了')).toBeInTheDocument()
  })

  it('shows no admin link for Muse even with system_settings.read and keeps the Muse wizard at 2 steps', async () => {
    const user = userEvent.setup()
    renderPage(['system_settings.read'])

    const dialog = await openWizard(user, 'Muse(実験的)')
    expect(within(dialog).queryByRole('link', { name: 'AI連携の設定を開く' })).not.toBeInTheDocument()
    await user.click(within(dialog).getByRole('button', { name: '次へ' }))
    expect(within(dialog).getByText('ステップ 2/2: 許可して完了')).toBeInTheDocument()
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

  it('toggles every selectable scope with すべて選択 in the personal token wizard', async () => {
    const user = userEvent.setup()
    renderPage()

    await screen.findByText('Claude Desktop')
    const dialog = await openWizard(user, '自分で作ったアプリ・個人トークン')
    await user.type(within(dialog).getByLabelText('名称'), 'Claude Code')
    await user.click(within(dialog).getByRole('button', { name: '次へ' }))

    const selectAll = within(dialog).getByLabelText('すべて選択')
    const scopeLabels = [
      '自分の勤怠を閲覧する',
      '自分の打刻を行う',
      '自分の月次勤怠下書きを作成・編集する',
      '自分の日次勤怠を編集する',
      '自分の月次勤怠下書きを検証する',
      '自分の月次勤怠を提出する',
      '自分の休暇(有給・特別休暇・代休)を閲覧する',
      '自分の有給・特別休暇を申請する',
      '自分の勤務予定を閲覧する',
      '承認者候補(氏名・所属)を検索する',
      '作業報告書を取り込む',
      '自分の通知を閲覧する',
      '自分の申請・タスクを閲覧する',
    ]

    await user.click(selectAll)
    for (const label of scopeLabels) {
      expect(within(dialog).getByLabelText(label)).toBeChecked()
    }

    await user.click(selectAll)
    for (const label of scopeLabels) {
      expect(within(dialog).getByLabelText(label)).not.toBeChecked()
    }
  })

  it('does not offer mcp_client as a manual registration type', async () => {
    const user = userEvent.setup()
    renderPage()

    await screen.findByText('Claude Desktop')
    const dialog = await openWizard(user, '自分で作ったアプリ・個人トークン')

    const typeSelect = within(dialog).getByLabelText('種別')
    const optionLabels = within(typeSelect).getAllByRole('option').map((option) => option.textContent)
    expect(optionLabels).toEqual(['APIクライアント', 'AIアプリケーション', '外部アプリケーション'])
    expect(optionLabels).not.toContain('MCPクライアント(Claude等)')
    expect(typeSelect).toHaveValue('api_client')
  })

  it('keeps 次へ disabled on the personal token wizard until the name is entered', async () => {
    const user = userEvent.setup()
    renderPage()

    await screen.findByText('Claude Desktop')
    const dialog = await openWizard(user, '自分で作ったアプリ・個人トークン')

    const next = within(dialog).getByRole('button', { name: '次へ' })
    expect(next).toBeDisabled()
    await user.type(within(dialog).getByLabelText('名称'), 'Claude Code')
    expect(next).toBeEnabled()
  })

  it('keeps 次へ disabled on the scope step until at least one scope is selected', async () => {
    const user = userEvent.setup()
    renderPage()

    await screen.findByText('Claude Desktop')
    const dialog = await openWizard(user, '自分で作ったアプリ・個人トークン')
    await user.type(within(dialog).getByLabelText('名称'), 'Claude Code')
    await user.click(within(dialog).getByRole('button', { name: '次へ' }))

    expect(within(dialog).getByRole('button', { name: '次へ' })).toBeDisabled()
    await user.click(within(dialog).getByLabelText('自分の勤怠を閲覧する'))
    expect(within(dialog).getByRole('button', { name: '次へ' })).toBeEnabled()
  })

  it('issues a token from the confirm step, shows it once and does not show it again after closing', async () => {
    const user = userEvent.setup()
    const registerSpy = vi.spyOn(integrationsApi, 'registerIntegration').mockResolvedValue({
      integration: integrations[0],
      token: 'plain-text-token-xyz',
    })
    renderPage()

    await screen.findByText('Claude Desktop')
    const dialog = await openWizard(user, '自分で作ったアプリ・個人トークン')
    await fillPersonalTokenStepsUntilConfirm(user, dialog)

    expect(within(dialog).getByText('ステップ 3/3: 確認して発行')).toBeInTheDocument()
    expect(wizardFinishButton(dialog)).toBeDisabled()
    await user.click(within(dialog).getByRole('button', { name: '発行' }))

    expect(registerSpy).toHaveBeenCalledWith({
      client_type: 'api_client',
      client_name: 'Claude Code',
      purpose: undefined,
      scopes: ['attendance:self:read'],
    })
    expect(await within(dialog).findByText('plain-text-token-xyz')).toBeInTheDocument()
    expect(within(dialog).getByText('一度のみ表示・必ずこの場でコピーしてください。閉じると二度と表示されません。')).toBeInTheDocument()
    expect(within(dialog).queryByRole('button', { name: '発行' })).not.toBeInTheDocument()
    await vi.waitFor(() => {
      expect(notify.success).toHaveBeenCalledWith('Claude Codeを登録しました')
    })

    expect(wizardFinishButton(dialog)).toBeEnabled()
    await user.click(wizardFinishButton(dialog))
    await vi.waitFor(() => {
      expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
    })
    expect(screen.queryByText('plain-text-token-xyz')).not.toBeInTheDocument()

    // 再度開いても前回のトークンは出ない
    const reopened = await openWizard(user, '自分で作ったアプリ・個人トークン')
    expect(within(reopened).queryByText('plain-text-token-xyz')).not.toBeInTheDocument()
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

  it('shows each 422 field error once with its field name on the confirm step and the rest in the summary', async () => {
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
    const dialog = await openWizard(user, '自分で作ったアプリ・個人トークン')
    await fillPersonalTokenStepsUntilConfirm(user, dialog)
    await user.click(within(dialog).getByRole('button', { name: '発行' }))

    expect(await within(dialog).findByText('入力内容を確認してください。')).toBeInTheDocument()
    for (const messages of Object.values(errors)) {
      expect(within(dialog).getAllByText(messages[0])).toHaveLength(1)
    }
    expect(within(dialog).getByText('名称:')).toBeInTheDocument()
    expect(within(dialog).queryByText('最初のエラーの文')).not.toBeInTheDocument()
    expect(within(dialog).getByRole('button', { name: '発行' })).toBeEnabled()
    expect(wizardFinishButton(dialog)).toBeDisabled()
  })

  it('offers 許可する操作を変更 only for active integrations and opens the scope dialog from the menu', async () => {
    const user = userEvent.setup()
    renderPage()

    await screen.findByText('Claude Desktop')
    expect(screen.queryByRole('button', { name: '旧連携の操作' })).not.toBeInTheDocument()

    await user.click(screen.getByRole('button', { name: 'Claude Desktopの操作' }))
    await user.click(await screen.findByRole('menuitem', { name: '許可する操作を変更' }))

    const dialog = await screen.findByRole('dialog')
    expect(within(dialog).getByText('許可する操作を変更')).toBeInTheDocument()
    expect(within(dialog).getByRole('button', { name: '保存' })).toBeDisabled()
  })

  it('hides 許可する操作を変更 for a stopped integration', async () => {
    renderPage()

    await screen.findByText('旧連携')
    expect(screen.getAllByRole('button', { name: /の操作$/ })).toHaveLength(2)
    expect(screen.queryByRole('menuitem', { name: '許可する操作を変更' })).not.toBeInTheDocument()
  })

  it('shows the empty state that points to the entry section', async () => {
    vi.spyOn(integrationsApi, 'fetchMyIntegrations').mockResolvedValue([])
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })
    render(
      <QueryClientProvider client={queryClient}>
        <AuthContext.Provider value={authValue()}>
          <MemoryRouter>
            <MyIntegrationsPage />
          </MemoryRouter>
        </AuthContext.Provider>
      </QueryClientProvider>,
    )

    expect(await screen.findByText('まだ連携していません。上の「連携を始める」から始めてください')).toBeInTheDocument()
  })
})
