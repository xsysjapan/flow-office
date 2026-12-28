import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { ApiError } from '../../api/client'
import * as integrationsApi from '../../api/integrations'
import * as oauthClientsApi from '../../api/oauthClients'
import type { ApplicationIntegration, IntegrationScopeType, OAuthClientState, User } from '../../api/types'
import { AuthContext, type AuthContextValue } from '../../auth/AuthContext'
import { notify } from '../../lib/notify'
import { getMcpEndpointUrl } from '../../lib/mcpEndpoint'
import { MyIntegrationsPage } from './MyIntegrationsPage'
import { SELECTABLE_SCOPES } from './integrationScopes'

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

// 無効化中の連携(一覧APIは無効化済み(disabled)を返す。削除済み(revoked)は返さない)
const disabledIntegration: ApplicationIntegration = {
  id: 'integration-2',
  owner_type: 'personal',
  owner_user_id: 'user-1',
  client_type: 'api_client',
  client_name: '検証用ツール',
  purpose: null,
  status: 'disabled',
  last_used_at: null,
  scopes: ['attendance:self:read'],
  allows_write_scopes: false,
  revoked_reason: null,
  created_at: '2026-07-03T09:00:00+09:00',
}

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

/** 承認権限のある社員が付与できるスコープ(選択肢の全件) */
const ALL_GRANTABLE_SCOPES: IntegrationScopeType[] = SELECTABLE_SCOPES.map((scope) => scope.value)
/** 一般社員が付与できるスコープ(承認系を含まない) */
const GENERAL_GRANTABLE_SCOPES = ALL_GRANTABLE_SCOPES.filter((scope) => !scope.startsWith('approvals:'))

function renderPage(
  permissions: string[] = [],
  list: ApplicationIntegration[] = integrations,
  grantable: () => Promise<{ data: IntegrationScopeType[] }> = () => Promise.resolve({ data: ALL_GRANTABLE_SCOPES }),
) {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  vi.spyOn(integrationsApi, 'fetchMyIntegrations').mockResolvedValue(list)
  vi.spyOn(integrationsApi, 'fetchGrantableScopes').mockImplementation(grantable)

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

/** 個人トークンのウィザードで、名称を入れて手順2(許可する操作)まで進める。 */
async function goToPersonalTokenScopeStep(user: ReturnType<typeof userEvent.setup>, dialog: HTMLElement) {
  await user.type(within(dialog).getByLabelText('名称'), 'Claude Code')
  await user.click(within(dialog).getByRole('button', { name: '次へ' }))
}

/** 個人トークンのウィザードで、名称と許可する操作を入れて手順3まで進める。 */
async function fillPersonalTokenStepsUntilConfirm(user: ReturnType<typeof userEvent.setup>, dialog: HTMLElement) {
  await goToPersonalTokenScopeStep(user, dialog)
  await user.click(await within(dialog).findByLabelText('自分の勤怠を閲覧する'))
  await user.click(within(dialog).getByRole('button', { name: '次へ' }))
}

describe('MyIntegrationsPage', () => {
  beforeEach(() => {
    vi.mocked(notify.success).mockClear()
  })

  // API呼び出しのspyを毎テスト戻す(呼び出し回数・once指定が前のテストから持ち越されないように)
  afterEach(() => {
    vi.restoreAllMocks()
  })

  it('lists integrations with type, status and connection date', async () => {
    renderPage()

    expect(await screen.findByText('Claude Desktop')).toBeInTheDocument()
    expect(screen.getByText('自作アプリ')).toBeInTheDocument()
    expect(screen.getAllByText('有効')).toHaveLength(2)
    expect(screen.getByRole('columnheader', { name: '接続日' })).toBeInTheDocument()
    expect(screen.getByText(new Date('2026-07-01T09:00:00+09:00').toLocaleDateString('ja-JP'))).toBeInTheDocument()
  })

  it('lets the 許可された操作 cell wrap instead of forcing the table wider', async () => {
    renderPage()

    const row = (await screen.findByText('Claude Desktop')).closest('tr')
    if (!row) throw new Error('row not found')
    const scopeCell = within(row).getAllByRole('cell')[2]
    expect(scopeCell).toHaveClass('whitespace-normal')
    expect(scopeCell).not.toHaveClass('whitespace-nowrap')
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

  it('offers the menu on each listed integration and no reissue/delete item until it is opened', async () => {
    renderPage()

    await screen.findByText('Claude Desktop')

    expect(screen.getAllByRole('button', { name: /の操作$/ })).toHaveLength(2)
    expect(screen.queryByRole('button', { name: 'トークン再発行' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: '削除する' })).not.toBeInTheDocument()
  })

  it('shows 有効 for active and 無効 for disabled integrations', async () => {
    renderPage(undefined, [...integrations, disabledIntegration])

    expect(await screen.findByText('検証用ツール')).toBeInTheDocument()
    expect(screen.getAllByText('有効')).toHaveLength(2)
    expect(screen.getByText('無効')).toBeInTheDocument()
  })

  it('shows 無効化する, 許可する操作を変更, トークン再発行 and 削除する for an active API integration', async () => {
    const user = userEvent.setup()
    renderPage()

    await screen.findByText('自作アプリ')
    await user.click(screen.getByRole('button', { name: '自作アプリの操作' }))

    const items = await screen.findAllByRole('menuitem')
    expect(items.map((item) => item.textContent)).toEqual(['無効化する', '許可する操作を変更', 'トークン再発行', '削除する'])
  })

  it('shows mcp_client rows as MCP連携 without a reissue menu item, but still allows disabling and deleting', async () => {
    const user = userEvent.setup()
    renderPage()

    await screen.findByText('Claude Desktop')
    expect(screen.getByText('MCP連携')).toBeInTheDocument()

    await user.click(screen.getByRole('button', { name: 'Claude Desktopの操作' }))
    const items = await screen.findAllByRole('menuitem')
    expect(items.map((item) => item.textContent)).toEqual(['無効化する', '許可する操作を変更', '削除する'])
    expect(screen.queryByRole('menuitem', { name: 'トークン再発行' })).not.toBeInTheDocument()
  })

  it('shows only 有効化する and 削除する in the menu of a disabled integration', async () => {
    const user = userEvent.setup()
    renderPage(undefined, [disabledIntegration])

    await user.click(await screen.findByRole('button', { name: '検証用ツールの操作' }))
    const items = await screen.findAllByRole('menuitem')
    expect(items.map((item) => item.textContent)).toEqual(['有効化する', '削除する'])
  })

  it('disables an active integration immediately without a confirmation and shows a toast', async () => {
    const user = userEvent.setup()
    const disableSpy = vi
      .spyOn(integrationsApi, 'disableIntegration')
      .mockResolvedValue({ ...integrations[0], status: 'disabled' })
    renderPage()

    await screen.findByText('Claude Desktop')
    await user.click(screen.getByRole('button', { name: 'Claude Desktopの操作' }))
    await user.click(await screen.findByRole('menuitem', { name: '無効化する' }))

    expect(disableSpy).toHaveBeenCalledWith('integration-1')
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
    await vi.waitFor(() => {
      expect(notify.success).toHaveBeenCalledWith('Claude Desktopを無効化しました')
    })
  })

  it('enables a disabled integration immediately without a confirmation and shows a toast', async () => {
    const user = userEvent.setup()
    const enableSpy = vi
      .spyOn(integrationsApi, 'enableIntegration')
      .mockResolvedValue({ ...disabledIntegration, status: 'active' })
    renderPage(undefined, [disabledIntegration])

    await user.click(await screen.findByRole('button', { name: '検証用ツールの操作' }))
    await user.click(await screen.findByRole('menuitem', { name: '有効化する' }))

    expect(enableSpy).toHaveBeenCalledWith('integration-2')
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
    await vi.waitFor(() => {
      expect(notify.success).toHaveBeenCalledWith('検証用ツールを有効化しました')
    })
  })

  it('refetches the list after disabling, so the row shows 無効 and 有効化する', async () => {
    const user = userEvent.setup()
    const listSpy = vi
      .spyOn(integrationsApi, 'fetchMyIntegrations')
      .mockResolvedValueOnce(integrations)
      .mockResolvedValue([{ ...integrations[0], status: 'disabled' }, integrations[1]])
    vi.spyOn(integrationsApi, 'disableIntegration').mockResolvedValue({ ...integrations[0], status: 'disabled' })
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

    await screen.findByText('Claude Desktop')
    await user.click(screen.getByRole('button', { name: 'Claude Desktopの操作' }))
    await user.click(await screen.findByRole('menuitem', { name: '無効化する' }))

    await vi.waitFor(() => {
      expect(listSpy).toHaveBeenCalledTimes(2)
      expect(screen.getByText('無効')).toBeInTheDocument()
    })
    await user.click(screen.getByRole('button', { name: 'Claude Desktopの操作' }))
    expect(await screen.findByRole('menuitem', { name: '有効化する' })).toBeInTheDocument()
    expect(screen.queryByRole('menuitem', { name: '無効化する' })).not.toBeInTheDocument()
  })

  it('shows the error of a failed disable above the list', async () => {
    const user = userEvent.setup()
    vi.spyOn(integrationsApi, 'disableIntegration').mockRejectedValue(new ApiError(422, 'この連携は無効化できません。'))
    renderPage()

    await screen.findByText('Claude Desktop')
    await user.click(screen.getByRole('button', { name: 'Claude Desktopの操作' }))
    await user.click(await screen.findByRole('menuitem', { name: '無効化する' }))

    expect(await screen.findByText('この連携は無効化できません。')).toBeInTheDocument()
    expect(notify.success).not.toHaveBeenCalled()
  })

  it('toggles every selectable scope with すべて選択 in the personal token wizard', async () => {
    const user = userEvent.setup()
    renderPage()

    await screen.findByText('Claude Desktop')
    const dialog = await openWizard(user, '自分で作ったアプリ・個人トークン')
    await goToPersonalTokenScopeStep(user, dialog)

    const selectAll = await within(dialog).findByLabelText('すべて選択')
    const scopeLabels = [
      '自分の勤怠を閲覧する',
      '自分の打刻を行う',
      '自分の打刻を訂正・削除する',
      '自分の月次勤怠下書きを作成・編集する',
      '自分の日次勤怠を編集する',
      '自分の月次勤怠下書きを検証する',
      '自分の月次勤怠を提出する',
      '自分の休暇(有給・特別休暇・代休)を閲覧する',
      '自分の休暇(有給・特別休暇・代休・振替休日)を申請・取消する',
      '自分の勤務予定を閲覧する',
      '承認者候補(氏名・所属)を検索する',
      '作業報告書を取り込む',
      '自分の通知を閲覧する',
      '自分の申請・タスクを閲覧する',
      '自分が承認者の申請を閲覧する',
      '自分が承認者の申請を承認・差戻し・却下する',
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
    await goToPersonalTokenScopeStep(user, dialog)

    expect(within(dialog).getByRole('button', { name: '次へ' })).toBeDisabled()
    await user.click(await within(dialog).findByLabelText('自分の勤怠を閲覧する'))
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
      integration: integrations[1],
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

  it('removes the integration from the list after deleting it, by refetching the list', async () => {
    const user = userEvent.setup()
    const listSpy = vi
      .spyOn(integrationsApi, 'fetchMyIntegrations')
      .mockResolvedValueOnce(integrations)
      .mockResolvedValue(integrations.filter((integration) => integration.id !== 'integration-1'))
    const revokeSpy = vi
      .spyOn(integrationsApi, 'revokeIntegration')
      .mockResolvedValue({ ...integrations[0], status: 'revoked', revoked_reason: 'user' })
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

    await screen.findByText('Claude Desktop')
    await user.click(screen.getByRole('button', { name: 'Claude Desktopの操作' }))
    await user.click(await screen.findByRole('menuitem', { name: '削除する' }))
    const dialog = await screen.findByRole('dialog')
    await user.click(within(dialog).getByRole('button', { name: '削除する' }))

    expect(revokeSpy).toHaveBeenCalledWith('integration-1')
    await vi.waitFor(() => {
      expect(listSpy).toHaveBeenCalledTimes(2)
      expect(screen.queryByText('Claude Desktop')).not.toBeInTheDocument()
    })
    expect(screen.getByText('自作アプリ')).toBeInTheDocument()
  })

  it('opens a confirmation dialog from the menu before deleting an integration and shows a toast', async () => {
    const user = userEvent.setup()
    const revokeSpy = vi.spyOn(integrationsApi, 'revokeIntegration').mockResolvedValue(integrations[0])
    renderPage()

    await screen.findByText('Claude Desktop')
    await user.click(screen.getByRole('button', { name: 'Claude Desktopの操作' }))
    await user.click(await screen.findByRole('menuitem', { name: '削除する' }))

    const dialog = await screen.findByRole('dialog')
    expect(within(dialog).getByText('連携を削除しますか?')).toBeInTheDocument()
    expect(within(dialog).getByText(/削除すると元に戻せません。必要な場合は新しく連携し直してください。/)).toBeInTheDocument()
    expect(within(dialog).getByText(/一時的に止めるだけなら「無効化」を使ってください。/)).toBeInTheDocument()
    expect(revokeSpy).not.toHaveBeenCalled()

    await user.click(within(dialog).getByRole('button', { name: '削除する' }))

    expect(revokeSpy).toHaveBeenCalledWith('integration-1')
    await vi.waitFor(() => {
      expect(notify.success).toHaveBeenCalledWith('Claude Desktopを削除しました')
    })
  })

  it('deletes a disabled integration through the confirmation dialog', async () => {
    const user = userEvent.setup()
    const revokeSpy = vi
      .spyOn(integrationsApi, 'revokeIntegration')
      .mockResolvedValue({ ...disabledIntegration, status: 'revoked', revoked_reason: 'user' })
    renderPage(undefined, [disabledIntegration])

    await user.click(await screen.findByRole('button', { name: '検証用ツールの操作' }))
    await user.click(await screen.findByRole('menuitem', { name: '削除する' }))
    const dialog = await screen.findByRole('dialog')
    await user.click(within(dialog).getByRole('button', { name: '削除する' }))

    expect(revokeSpy).toHaveBeenCalledWith('integration-2')
    await vi.waitFor(() => {
      expect(notify.success).toHaveBeenCalledWith('検証用ツールを削除しました')
    })
  })

  it('does not show the old 停止 wording anywhere on the page', async () => {
    const user = userEvent.setup()
    renderPage(undefined, [...integrations, disabledIntegration])

    await screen.findByText('Claude Desktop')
    expect(screen.queryByText(/停止/)).not.toBeInTheDocument()
    await user.click(screen.getByRole('button', { name: 'Claude Desktopの操作' }))
    await user.click(await screen.findByRole('menuitem', { name: '削除する' }))
    const dialog = await screen.findByRole('dialog')
    expect(within(dialog).queryByText(/停止/)).not.toBeInTheDocument()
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

  it('opens the scope dialog from the menu to 許可する操作を変更', async () => {
    const user = userEvent.setup()
    renderPage()

    await screen.findByText('Claude Desktop')

    await user.click(screen.getByRole('button', { name: 'Claude Desktopの操作' }))
    await user.click(await screen.findByRole('menuitem', { name: '許可する操作を変更' }))

    const dialog = await screen.findByRole('dialog')
    expect(within(dialog).getByText('許可する操作を変更')).toBeInTheDocument()
    expect(within(dialog).getByRole('button', { name: '保存' })).toBeDisabled()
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

  it('shows only the scopes a general employee can grant in the personal token wizard', async () => {
    const user = userEvent.setup()
    renderPage([], integrations, () => Promise.resolve({ data: GENERAL_GRANTABLE_SCOPES }))

    await screen.findByText('Claude Desktop')
    const dialog = await openWizard(user, '自分で作ったアプリ・個人トークン')
    await goToPersonalTokenScopeStep(user, dialog)

    expect(await within(dialog).findByLabelText('自分の勤怠を閲覧する')).toBeInTheDocument()
    expect(within(dialog).queryByLabelText('自分が承認者の申請を閲覧する')).not.toBeInTheDocument()
    expect(within(dialog).queryByLabelText('自分が承認者の申請を承認・差戻し・却下する')).not.toBeInTheDocument()
  })

  it('shows the approval scopes in the personal token wizard for a user who can grant them', async () => {
    const user = userEvent.setup()
    renderPage()

    await screen.findByText('Claude Desktop')
    const dialog = await openWizard(user, '自分で作ったアプリ・個人トークン')
    await goToPersonalTokenScopeStep(user, dialog)

    expect(await within(dialog).findByLabelText('自分が承認者の申請を閲覧する')).toBeInTheDocument()
    expect(within(dialog).getByLabelText('自分が承認者の申請を承認・差戻し・却下する')).toBeInTheDocument()
  })

  it('shows the same scope note for a general employee and an approver, without saying approval is not allowed', async () => {
    const user = userEvent.setup()
    const note =
      '自分のプロフィール参照は常に許可されます。承認は、承認者本人の連携だけで行えます。他人の勤怠閲覧・組織設定の変更は、この連携では行えません。'

    const general = renderPage([], integrations, () => Promise.resolve({ data: GENERAL_GRANTABLE_SCOPES }))
    await screen.findByText('Claude Desktop')
    let dialog = await openWizard(user, '自分で作ったアプリ・個人トークン')
    await goToPersonalTokenScopeStep(user, dialog)
    expect(await within(dialog).findByText(note)).toBeInTheDocument()
    expect(within(dialog).queryByText(/承認は行えません/)).not.toBeInTheDocument()
    general.unmount()

    renderPage()
    await screen.findByText('Claude Desktop')
    dialog = await openWizard(user, '自分で作ったアプリ・個人トークン')
    await goToPersonalTokenScopeStep(user, dialog)
    expect(await within(dialog).findByText(note)).toBeInTheDocument()
    expect(within(dialog).queryByText(/承認は行えません/)).not.toBeInTheDocument()
  })

  it('selects only the visible scopes with すべて選択 and issues the token with them', async () => {
    const user = userEvent.setup()
    const registerSpy = vi.spyOn(integrationsApi, 'registerIntegration').mockResolvedValue({
      integration: integrations[0],
      token: 'plain-text-token-visible',
    })
    renderPage([], integrations, () => Promise.resolve({ data: GENERAL_GRANTABLE_SCOPES }))

    await screen.findByText('Claude Desktop')
    const dialog = await openWizard(user, '自分で作ったアプリ・個人トークン')
    await goToPersonalTokenScopeStep(user, dialog)

    await user.click(await within(dialog).findByLabelText('すべて選択'))
    await user.click(within(dialog).getByRole('button', { name: '次へ' }))
    await user.click(within(dialog).getByRole('button', { name: '発行' }))

    expect(registerSpy).toHaveBeenCalledWith(expect.objectContaining({ scopes: GENERAL_GRANTABLE_SCOPES }))
  })

  it('shows a loading state and no scope choices until the grantable scopes arrive', async () => {
    const user = userEvent.setup()
    renderPage([], integrations, () => new Promise(() => {}))

    await screen.findByText('Claude Desktop')
    const dialog = await openWizard(user, '自分で作ったアプリ・個人トークン')
    await goToPersonalTokenScopeStep(user, dialog)

    expect(within(dialog).getByText('付与できる操作を読み込み中...')).toBeInTheDocument()
    expect(within(dialog).queryByLabelText('自分の勤怠を閲覧する')).not.toBeInTheDocument()
    expect(within(dialog).queryByLabelText('すべて選択')).not.toBeInTheDocument()
    expect(within(dialog).getByRole('button', { name: '次へ' })).toBeDisabled()
  })

  it('shows the error and no scope choices when the grantable scopes fail to load', async () => {
    const user = userEvent.setup()
    renderPage([], integrations, () => Promise.reject(new ApiError(500, '付与できる操作の取得に失敗しました。')))

    await screen.findByText('Claude Desktop')
    const dialog = await openWizard(user, '自分で作ったアプリ・個人トークン')
    await goToPersonalTokenScopeStep(user, dialog)

    expect(await within(dialog).findByText('付与できる操作の取得に失敗しました。')).toBeInTheDocument()
    expect(within(dialog).queryByLabelText('自分の勤怠を閲覧する')).not.toBeInTheDocument()
    expect(within(dialog).queryByLabelText('すべて選択')).not.toBeInTheDocument()
    expect(within(dialog).getByRole('button', { name: '次へ' })).toBeDisabled()
  })

  describe('OAuth2クライアントの信頼・ブロック・更新用の鍵', () => {
    function clientState(overrides: Partial<OAuthClientState> = {}): OAuthClientState {
      return {
        client_id: 'client-claude',
        client_name: 'Claude Desktop',
        redirect_uris: ['https://claude.ai/api/mcp/auth_callback'],
        recorded: true,
        trusted: true,
        trust_basis: 'rule',
        rule_snapshots: [],
        blocked: false,
        refresh_token_policy: 'rotate',
        is_confidential: false,
        trusted_changed_by_name: null,
        trusted_changed_at: null,
        blocked_changed_by_name: null,
        blocked_changed_at: null,
        rule_match: null,
        ...overrides,
      }
    }

    function mcpWith(state: OAuthClientState | null): ApplicationIntegration[] {
      return [{ ...integrations[0], oauth_client: state }, integrations[1]]
    }

    it('shows the trust state and the refresh key policy under the MCP link name, and nothing for a personal token', async () => {
      renderPage([], mcpWith(clientState()))

      const row = (await screen.findByText('Claude Desktop')).closest('tr') as HTMLElement
      expect(within(row).getByText('信頼済み')).toBeInTheDocument()
      expect(within(row).getByText('更新用の鍵: 入れ替える')).toBeInTheDocument()
      const tokenRow = screen.getByText('自作アプリ').closest('tr') as HTMLElement
      expect(within(tokenRow).queryByText('信頼済み')).not.toBeInTheDocument()
      expect(within(tokenRow).queryByText(/更新用の鍵/)).not.toBeInTheDocument()
    })

    it('shows 未信頼 and the blocked notice for a blocked untrusted client', async () => {
      renderPage([], mcpWith(clientState({ trusted: false, trust_basis: 'none', blocked: true })))

      const row = (await screen.findByText('Claude Desktop')).closest('tr') as HTMLElement
      expect(within(row).getByText('未信頼')).toBeInTheDocument()
      expect(within(row).getByText('ブロック中')).toBeInTheDocument()
      expect(within(row).getByText(/ブロックされているため、呼び出しできません。管理者に連絡してください。/)).toBeInTheDocument()
    })

    it('shows 入れ替えない in a warning color with the explanation, and 入れ替えない(機密) for a confidential client', async () => {
      renderPage([], mcpWith(clientState({ refresh_token_policy: 'reuse' })))

      const label = await screen.findByText('更新用の鍵: 入れ替えない')
      expect(label).toHaveClass('text-warning')
      expect(screen.getByText(/鍵が漏れると気づかずに使われる恐れがあります/)).toBeInTheDocument()
    })

    it('labels a confidential client as 入れ替えない(機密)', async () => {
      renderPage([], mcpWith(clientState({ is_confidential: true })))

      expect(await screen.findByText('更新用の鍵: 入れ替えない(機密)')).toBeInTheDocument()
    })

    it('offers 信頼を変える and 更新用の鍵の扱いを変える only for an MCP link with a known OAuth2 client', async () => {
      const user = userEvent.setup()
      renderPage([], mcpWith(clientState()))

      await screen.findByText('Claude Desktop')
      await user.click(screen.getByRole('button', { name: 'Claude Desktopの操作' }))
      expect(await screen.findByRole('menuitem', { name: '信頼を変える' })).toBeInTheDocument()
      expect(screen.getByRole('menuitem', { name: '更新用の鍵の扱いを変える' })).toBeInTheDocument()
      // 既存の操作は残る
      expect(screen.getByRole('menuitem', { name: '無効化する' })).toBeInTheDocument()
      expect(screen.getByRole('menuitem', { name: '許可する操作を変更' })).toBeInTheDocument()
      await user.keyboard('{Escape}')

      await user.click(screen.getByRole('button', { name: '自作アプリの操作' }))
      expect(await screen.findByRole('menuitem', { name: '削除する' })).toBeInTheDocument()
      expect(screen.queryByRole('menuitem', { name: '信頼を変える' })).not.toBeInTheDocument()
      expect(screen.queryByRole('menuitem', { name: '更新用の鍵の扱いを変える' })).not.toBeInTheDocument()
    })

    it('does not offer the refresh key change for a confidential client', async () => {
      const user = userEvent.setup()
      renderPage([], mcpWith(clientState({ is_confidential: true })))

      await screen.findByText('Claude Desktop')
      await user.click(screen.getByRole('button', { name: 'Claude Desktopの操作' }))
      expect(await screen.findByRole('menuitem', { name: '信頼を変える' })).toBeInTheDocument()
      expect(screen.queryByRole('menuitem', { name: '更新用の鍵の扱いを変える' })).not.toBeInTheDocument()
    })

    it('untrusts a trusted client after confirmation (no signed request from this screen) and refetches the list', async () => {
      const user = userEvent.setup()
      renderPage([], mcpWith(clientState()))
      const untrustSpy = vi
        .spyOn(oauthClientsApi, 'untrustOAuthClient')
        .mockResolvedValue({ data: clientState({ trusted: false }) })

      await screen.findByText('Claude Desktop')
      await user.click(screen.getByRole('button', { name: 'Claude Desktopの操作' }))
      await user.click(await screen.findByRole('menuitem', { name: '信頼を変える' }))
      const dialog = await screen.findByRole('dialog')
      expect(within(dialog).getByText('このOAuth2クライアントの信頼を解除しますか?')).toBeInTheDocument()
      expect(within(dialog).getByText('この設定は、このOAuth2クライアントを使う全員に適用されます。')).toBeInTheDocument()
      await user.click(within(dialog).getByRole('button', { name: '信頼を解除する' }))

      await vi.waitFor(() => expect(untrustSpy).toHaveBeenCalledWith('client-claude', {}))
      expect(notify.success).toHaveBeenCalledWith('信頼を解除しました')
    })

    it('trusts an untrusted client after confirmation', async () => {
      const user = userEvent.setup()
      renderPage([], mcpWith(clientState({ trusted: false, trust_basis: 'none' })))
      const trustSpy = vi.spyOn(oauthClientsApi, 'trustOAuthClient').mockResolvedValue({ data: clientState() })

      await screen.findByText('Claude Desktop')
      await user.click(screen.getByRole('button', { name: 'Claude Desktopの操作' }))
      await user.click(await screen.findByRole('menuitem', { name: '信頼を変える' }))
      const dialog = await screen.findByRole('dialog')
      expect(within(dialog).getByText('このOAuth2クライアントを信頼しますか?')).toBeInTheDocument()
      await user.click(within(dialog).getByRole('button', { name: '信頼する' }))

      await vi.waitFor(() => expect(trustSpy).toHaveBeenCalledWith('client-claude', {}))
    })

    it('changes the refresh key policy with a warning for 入れ替えない and shows the error when it fails', async () => {
      const user = userEvent.setup()
      renderPage([], mcpWith(clientState()))
      const policySpy = vi
        .spyOn(oauthClientsApi, 'changeOAuthClientRefreshPolicy')
        .mockRejectedValue(new ApiError(404, 'このOAuth2クライアントが見つかりません。'))

      await screen.findByText('Claude Desktop')
      await user.click(screen.getByRole('button', { name: 'Claude Desktopの操作' }))
      await user.click(await screen.findByRole('menuitem', { name: '更新用の鍵の扱いを変える' }))
      const dialog = await screen.findByRole('dialog')
      await user.click(within(dialog).getByRole('radio', { name: '入れ替えない' }))
      expect(within(dialog).getByText(/鍵が漏れると、30日間/)).toBeInTheDocument()
      await user.click(within(dialog).getByRole('button', { name: '変更する' }))

      await vi.waitFor(() => expect(policySpy).toHaveBeenCalledWith('client-claude', { refresh_token_policy: 'reuse' }))
      expect(await within(dialog).findByText('このOAuth2クライアントが見つかりません。')).toBeInTheDocument()
      expect(notify.success).not.toHaveBeenCalled()
    })
  })
})
