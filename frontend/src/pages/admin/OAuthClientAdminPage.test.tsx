import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import * as oauthClientsApi from '../../api/oauthClients'
import { ApiError } from '../../api/client'
import type { OAuthClient, OAuthClientCreated, OAuthClientState, User } from '../../api/types'
import { adminNavGroups, canAccessAdminItem } from '../../components/AdminLayout/adminNavGroups'
import { AuthContext, type AuthContextValue } from '../../auth/AuthContext'
import { notify } from '../../lib/notify'
import { OAuthClientAdminPage } from './OAuthClientAdminPage'
import {
  canEditOAuthClient,
  deleteConfirmDescription,
  hasRemainingError,
  hasSameNameClient,
  parseRedirectUris,
  registrationLabel,
  validateOAuthClientName,
  validateRedirectUris,
  validateRuleLabel,
  validateRuleRedirectUrl,
} from './oauthClientForm'

vi.mock('../../lib/notify', () => ({ notify: { success: vi.fn() } }))

function state(overrides: Partial<OAuthClientState> = {}): OAuthClientState {
  return {
    client_id: 'client-public-1',
    client_name: 'Claude Desktop',
    redirect_uris: ['https://claude.ai/api/mcp/auth_callback'],
    recorded: true,
    trusted: true,
    trust_basis: 'pre_registered',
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

const clients: OAuthClient[] = [
  {
    client_id: 'client-public-1',
    name: 'Claude Desktop',
    redirect_uris: ['https://claude.ai/api/mcp/auth_callback'],
    is_confidential: false,
    token_endpoint_auth_method: 'none',
    registration_type: 'pre_registered',
    registered_via: 'pre_registered',
    client_state: state(),
    integration_count: 2,
    created_at: '2026-07-01T00:00:00+09:00',
    is_orphan: false,
  },
  {
    client_id: 'client-dcr-2',
    name: '自動登録アプリ',
    redirect_uris: ['http://localhost:3000/callback'],
    is_confidential: false,
    token_endpoint_auth_method: 'none',
    registration_type: 'dynamic',
    registered_via: 'dcr',
    client_state: state({
      client_id: 'client-dcr-2',
      client_name: '自動登録アプリ',
      redirect_uris: ['http://localhost:3000/callback'],
      trusted: true,
      trust_basis: 'rule',
      rule_snapshots: [{ redirect_url: 'http://localhost:3000/callback', label: 'Muse' }],
      refresh_token_policy: 'reuse',
      trusted_changed_by_name: null,
      trusted_changed_at: '2026-12-27T08:10:00+09:00',
    }),
    integration_count: 0,
    created_at: '2026-07-10T00:00:00+09:00',
    is_orphan: false,
  },
  {
    client_id: 'client-orphan-3',
    name: '消えたアプリ',
    redirect_uris: [],
    is_confidential: false,
    token_endpoint_auth_method: null,
    registration_type: 'unknown',
    registered_via: 'pre_registered',
    client_state: state({
      client_id: 'client-orphan-3',
      client_name: '消えたアプリ',
      redirect_uris: [],
      trusted: false,
      trust_basis: 'none',
    }),
    integration_count: 1,
    created_at: null,
    is_orphan: true,
  },
]

/** まだ許可されていない(backendに記録が無い)DCRのOAuth2クライアント。 */
const unconnectedClient: OAuthClient = {
  client_id: 'client-new-4',
  name: '未接続アプリ',
  redirect_uris: [],
  is_confidential: false,
  token_endpoint_auth_method: 'none',
  registration_type: 'dynamic',
  registered_via: 'dcr',
  client_state: state({
    client_id: 'client-new-4',
    client_name: '未接続アプリ',
    redirect_uris: [],
    recorded: false,
    trusted: true,
    trust_basis: null,
    rule_match: 'matches',
  }),
  integration_count: 0,
  created_at: '2026-12-27T00:00:00+09:00',
  is_orphan: false,
}

const blockedClient: OAuthClient = {
  ...clients[0],
  client_id: 'client-blocked-5',
  name: 'ブロックされたアプリ',
  is_confidential: true,
  token_endpoint_auth_method: 'client_secret_basic',
  client_state: state({
    client_id: 'client-blocked-5',
    client_name: 'ブロックされたアプリ',
    blocked: true,
    is_confidential: true,
    refresh_token_policy: 'reuse',
  }),
}

const ADMIN_PERMISSIONS = ['oauth_client.manage', 'oauth_client.trust']

function authValue(permissions: string[]): AuthContextValue {
  const user: User = {
    id: 'user-1',
    name: '管理者 花子',
    email: 'admin@example.com',
    department: '情報システム部',
    job_title: '管理者',
    employment_status: 'active',
    last_login_at: null,
    effective_permissions: permissions,
  }
  return {
    user,
    status: 'authenticated',
    login: vi.fn(),
    completeLogin: vi.fn(),
    applySession: vi.fn(),
    logout: vi.fn(),
  }
}

function renderPage(permissions: string[] = ADMIN_PERMISSIONS) {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })
  render(
    <QueryClientProvider client={queryClient}>
      <AuthContext.Provider value={authValue(permissions)}>
        <MemoryRouter initialEntries={['/admin/oauth-clients']}>
          <OAuthClientAdminPage />
        </MemoryRouter>
      </AuthContext.Provider>
    </QueryClientProvider>,
  )
  return queryClient
}

function rowOf(name: string): HTMLElement {
  const row = screen.getByText(name).closest('tr')
  if (!row) throw new Error(`row not found: ${name}`)
  return row
}

async function openRowAction(user: ReturnType<typeof userEvent.setup>, name: string, action: string) {
  await user.click(within(rowOf(name)).getByRole('button', { name: `${name}の操作` }))
  await user.click(await screen.findByRole('menuitem', { name: action }))
}

function spyList(data: OAuthClient[] = clients) {
  return vi.spyOn(oauthClientsApi, 'fetchOAuthClients').mockResolvedValue({ data })
}

function createdResult(overrides: Partial<OAuthClientCreated> = {}): OAuthClientCreated {
  return {
    client_id: 'new-client-id',
    name: 'テストアプリ',
    redirect_uris: ['https://example.com/callback'],
    is_confidential: false,
    token_endpoint_auth_method: 'none',
    registration_type: 'pre_registered',
    registered_via: 'pre_registered',
    client_state: state({ client_id: 'new-client-id', trusted: false, trust_basis: 'admin_registered' }),
    integration_count: 0,
    created_at: '2026-12-24T00:00:00+09:00',
    is_orphan: false,
    client_secret: null,
    ...overrides,
  }
}

describe('OAuthClientAdminPage', () => {
  beforeEach(() => {
    vi.restoreAllMocks()
    vi.mocked(notify.success).mockClear()
    vi.spyOn(oauthClientsApi, 'fetchOAuthAutoTrustRules').mockResolvedValue({ data: [] })
  })

  it('has the two tabs, OAuth2クライアント and 自動信頼ルール', async () => {
    spyList()
    renderPage()

    expect(await screen.findByRole('tab', { name: 'OAuth2クライアント' })).toHaveAttribute('data-state', 'active')
    expect(screen.getByRole('tab', { name: '自動信頼ルール' })).toBeInTheDocument()
  })

  it('lists clients with registration, type, redirect URL, trust with its basis, state, refresh key policy and the row menu', async () => {
    spyList()
    renderPage()

    expect(await screen.findByText('Claude Desktop')).toBeInTheDocument()
    expect(within(screen.getByRole('table')).getAllByRole('columnheader').map((header) => header.textContent)).toEqual([
      '名前・登録・種別',
      'リダイレクトURL',
      '信頼',
      '更新方式',
      '操作',
    ])
    const row = rowOf('Claude Desktop')
    expect(within(row).getByText('事前登録・公開・連携 2件')).toBeInTheDocument()
    expect(within(row).getByText('https://claude.ai/api/mcp/auth_callback')).toBeInTheDocument()
    expect(within(row).getByText('信頼済み')).toBeInTheDocument()
    expect(within(row).getByText(/信頼の根拠: 事前登録/)).toBeInTheDocument()
    expect(within(row).queryByText('通常')).not.toBeInTheDocument()
    expect(within(row).getByText('毎回更新')).toBeInTheDocument()
    expect(within(row).getByText('client-public-1')).toBeInTheDocument()

    const dcr = rowOf('自動登録アプリ')
    expect(within(dcr).getByText('自動(DCR)・公開・連携 0件')).toBeInTheDocument()
    expect(within(dcr).getByText(/信頼の根拠: 自動信頼ルール「Muse」/)).toBeInTheDocument()
    expect(within(dcr).getByText('固定')).toBeInTheDocument()
    expect(screen.queryByText('認定済み')).not.toBeInTheDocument()
  })

  it('shows 未接続 with the auto-trust rule match for an unrecorded client, without a trust badge', async () => {
    spyList([unconnectedClient, { ...unconnectedClient, client_id: 'client-new-5', name: '未接続の別アプリ', client_state: state({ recorded: false, rule_match: 'no_match' }) }])
    renderPage()

    await screen.findByText('未接続アプリ')
    const row = rowOf('未接続アプリ')
    expect(await within(row).findByText('未接続')).toBeInTheDocument()
    expect(within(row).getByText('ルールに一致')).toHaveClass('whitespace-nowrap')
    expect(within(row).queryByText('信頼済み')).not.toBeInTheDocument()
    expect(within(row).getByText('—')).toBeInTheDocument()
    expect(within(rowOf('未接続の別アプリ')).getByText('ルールに不一致')).toBeInTheDocument()
  })

  it('shows the blocked badge next to the trust badge (no separate state column) and 固定 with (機密) for a confidential client', async () => {
    spyList([blockedClient])
    renderPage()

    await screen.findByText('ブロックされたアプリ')
    const row = rowOf('ブロックされたアプリ')
    expect(await within(row).findByText('ブロック中')).toBeInTheDocument()
    expect(within(row).getByText('固定')).toHaveClass('whitespace-nowrap')
    expect(within(row).getByText('(機密)')).toBeInTheDocument()
  })

  it('offers edit only for non-DCR, non-orphan clients, and always offers delete in the row menu', async () => {
    spyList()
    const user = userEvent.setup()
    renderPage()
    await screen.findByText('Claude Desktop')

    await user.click(within(rowOf('自動登録アプリ')).getByRole('button', { name: '自動登録アプリの操作' }))
    expect(await screen.findByRole('menuitem', { name: '削除する' })).toBeInTheDocument()
    expect(screen.queryByRole('menuitem', { name: '編集' })).not.toBeInTheDocument()
    await user.keyboard('{Escape}')

    expect(within(rowOf('消えたアプリ')).getByText('MCPに存在しません')).toBeInTheDocument()
    // 種別(認証方式が不明)と登録(不明)の2か所に「不明」が出る(「不明・不明」の1つの文字列)。
    expect(within(rowOf('消えたアプリ')).getByText('事前登録・不明・連携 1件')).toBeInTheDocument()
    await user.click(within(rowOf('消えたアプリ')).getByRole('button', { name: '消えたアプリの操作' }))
    expect(await screen.findByRole('menuitem', { name: '削除する' })).toBeInTheDocument()
    expect(screen.queryByRole('menuitem', { name: '編集' })).not.toBeInTheDocument()
    await user.keyboard('{Escape}')

    await user.click(within(rowOf('Claude Desktop')).getByRole('button', { name: 'Claude Desktopの操作' }))
    expect(await screen.findByRole('menuitem', { name: '編集' })).toBeInTheDocument()
  })

  it('offers 信頼を解除 for a trusted client and 信頼する for an untrusted one', async () => {
    spyList()
    const user = userEvent.setup()
    renderPage()
    await screen.findByText('Claude Desktop')

    await user.click(within(rowOf('Claude Desktop')).getByRole('button', { name: 'Claude Desktopの操作' }))
    expect(await screen.findByRole('menuitem', { name: '信頼を解除' })).toBeInTheDocument()
    expect(screen.queryByRole('menuitem', { name: '信頼する' })).not.toBeInTheDocument()
    await user.keyboard('{Escape}')

    await user.click(within(rowOf('消えたアプリ')).getByRole('button', { name: '消えたアプリの操作' }))
    expect(await screen.findByRole('menuitem', { name: '信頼する' })).toBeInTheDocument()
  })

  it('hides the block operations and keeps trust and refresh-key operations for a user without oauth_client.trust', async () => {
    spyList()
    const user = userEvent.setup()
    renderPage(['oauth_client.manage'])
    await screen.findByText('Claude Desktop')

    await user.click(within(rowOf('Claude Desktop')).getByRole('button', { name: 'Claude Desktopの操作' }))
    expect(await screen.findByRole('menuitem', { name: '信頼を解除' })).toBeInTheDocument()
    expect(screen.getByRole('menuitem', { name: 'リフレッシュトークンの更新方式を変える' })).toBeInTheDocument()
    expect(screen.queryByRole('menuitem', { name: 'ブロックする' })).not.toBeInTheDocument()
    expect(screen.queryByRole('menuitem', { name: 'ブロックを解除' })).not.toBeInTheDocument()
  })

  it('does not offer the refresh key operation for a confidential client', async () => {
    spyList([blockedClient])
    const user = userEvent.setup()
    renderPage()
    await screen.findByText('ブロックされたアプリ')

    await user.click(within(rowOf('ブロックされたアプリ')).getByRole('button', { name: 'ブロックされたアプリの操作' }))
    expect(await screen.findByRole('menuitem', { name: 'ブロックを解除' })).toBeInTheDocument()
    expect(screen.queryByRole('menuitem', { name: 'リフレッシュトークンの更新方式を変える' })).not.toBeInTheDocument()
  })

  it('confirms the block with the impact and its separation from disable and delete, then blocks and refreshes the list', async () => {
    const fetchSpy = spyList()
    const blockSpy = vi
      .spyOn(oauthClientsApi, 'blockOAuthClient')
      .mockResolvedValue({ data: state({ blocked: true }) })
    const user = userEvent.setup()
    renderPage()
    await screen.findByText('Claude Desktop')
    const listCallsBefore = fetchSpy.mock.calls.length

    await openRowAction(user, 'Claude Desktop', 'ブロックする')
    const dialog = await screen.findByRole('dialog')
    expect(within(dialog).getByText('このOAuth2クライアントをブロックしますか?')).toBeInTheDocument()
    expect(
      within(dialog).getByText(
        'ブロックはこのOAuth2クライアントだけに効きます。接続のたびに新しい client_id を作るアプリ(Museなど)は、自動信頼ルールのタブでルールを削除するか初期の信頼を未信頼に戻してください。',
      ),
    ).toBeInTheDocument()
    expect(
      within(dialog).getByText(
        'このOAuth2クライアントの新しい許可を止め、すでにある連携の呼び出しも止めます。トークンは失効しません。解除すると元に戻ります。無効化・削除とは別の操作です。',
      ),
    ).toBeInTheDocument()
    expect(blockSpy).not.toHaveBeenCalled()

    await user.click(within(dialog).getByRole('button', { name: 'ブロックする' }))

    await waitFor(() => expect(blockSpy).toHaveBeenCalledWith('client-public-1'))
    expect(notify.success).toHaveBeenCalledWith('Claude Desktopをブロックしました')
    await waitFor(() => expect(fetchSpy.mock.calls.length).toBeGreaterThan(listCallsBefore))
  })

  it('unblocks after confirmation', async () => {
    spyList([blockedClient])
    const unblockSpy = vi.spyOn(oauthClientsApi, 'unblockOAuthClient').mockResolvedValue({ data: state() })
    const user = userEvent.setup()
    renderPage()
    await screen.findByText('ブロックされたアプリ')

    await openRowAction(user, 'ブロックされたアプリ', 'ブロックを解除')
    const dialog = await screen.findByRole('dialog')
    await user.click(within(dialog).getByRole('button', { name: 'ブロックを解除する' }))

    await waitFor(() => expect(unblockSpy).toHaveBeenCalledWith('client-blocked-5'))
    expect(notify.success).toHaveBeenCalledWith('ブロックされたアプリのブロックを解除しました')
  })

  it('keeps the block dialog open and shows the error when blocking fails', async () => {
    spyList()
    vi.spyOn(oauthClientsApi, 'blockOAuthClient').mockRejectedValue(new ApiError(403, 'ブロックする権限がありません。'))
    const user = userEvent.setup()
    renderPage()
    await screen.findByText('Claude Desktop')

    await openRowAction(user, 'Claude Desktop', 'ブロックする')
    await user.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'ブロックする' }))

    expect(await screen.findByText('ブロックする権限がありません。')).toBeInTheDocument()
    expect(screen.getByRole('dialog')).toBeInTheDocument()
    expect(notify.success).not.toHaveBeenCalled()
  })

  it('trusts an untrusted client after confirming that it applies to everyone (no signed request from the admin screen)', async () => {
    spyList()
    const trustSpy = vi.spyOn(oauthClientsApi, 'trustOAuthClient').mockResolvedValue({ data: state({ trusted: true }) })
    const user = userEvent.setup()
    renderPage()
    await screen.findByText('Claude Desktop')

    await openRowAction(user, '消えたアプリ', '信頼する')
    const dialog = await screen.findByRole('dialog')
    expect(within(dialog).getByText('この設定は、このOAuth2クライアントを使う全員に適用されます。')).toBeInTheDocument()
    await user.click(within(dialog).getByRole('button', { name: '信頼する' }))

    await waitFor(() => expect(trustSpy).toHaveBeenCalledWith('client-orphan-3', {}))
  })

  it('untrusts a trusted client after confirmation', async () => {
    spyList()
    const untrustSpy = vi.spyOn(oauthClientsApi, 'untrustOAuthClient').mockResolvedValue({ data: state({ trusted: false }) })
    const user = userEvent.setup()
    renderPage()
    await screen.findByText('Claude Desktop')

    await openRowAction(user, 'Claude Desktop', '信頼を解除')
    const dialog = await screen.findByRole('dialog')
    expect(within(dialog).getByText(/すでにある連携は残ります/)).toBeInTheDocument()
    await user.click(within(dialog).getByRole('button', { name: '信頼を解除する' }))

    await waitFor(() => expect(untrustSpy).toHaveBeenCalledWith('client-public-1', {}))
    expect(notify.success).toHaveBeenCalledWith('信頼を解除しました')
  })

  it('changes the refresh key policy and warns when 固定 is chosen', async () => {
    spyList()
    const policySpy = vi
      .spyOn(oauthClientsApi, 'changeOAuthClientRefreshPolicy')
      .mockResolvedValue({ data: state({ refresh_token_policy: 'reuse' }) })
    const user = userEvent.setup()
    renderPage()
    await screen.findByText('Claude Desktop')

    await openRowAction(user, 'Claude Desktop', 'リフレッシュトークンの更新方式を変える')
    const dialog = await screen.findByRole('dialog')
    expect(within(dialog).queryByText(/リフレッシュトークンが漏れると/)).not.toBeInTheDocument()
    await user.click(within(dialog).getByRole('radio', { name: '固定' }))
    expect(within(dialog).getByText(/リフレッシュトークンが漏れると、30日間/)).toBeInTheDocument()
    await user.click(within(dialog).getByRole('button', { name: '変更する' }))

    await waitFor(() => expect(policySpy).toHaveBeenCalledWith('client-public-1', { refresh_token_policy: 'reuse' }))
    expect(notify.success).toHaveBeenCalledWith('リフレッシュトークンの更新方式を変えました', { description: '次の更新から反映されます。' })
  })

  it('shows the empty state when no OAuth2 client is registered', async () => {
    spyList([])
    renderPage()

    expect(await screen.findByText('OAuth2クライアントはまだありません。')).toBeInTheDocument()
  })

  it('shows the backend message when the MCP server is not available', async () => {
    vi.spyOn(oauthClientsApi, 'fetchOAuthClients').mockRejectedValue(
      new ApiError(422, 'OAuth2クライアントの管理サーバー(MCP)に接続できませんでした。'),
    )
    renderPage()

    expect(await screen.findByText('OAuth2クライアントの管理サーバー(MCP)に接続できませんでした。')).toBeInTheDocument()
  })

  it('copies the full client id from the table', async () => {
    spyList()
    const user = userEvent.setup()
    // userEvent.setup() が clipboard を差し替えるため、その後にモックを入れる。
    const writeText = vi.fn().mockResolvedValue(undefined)
    Object.defineProperty(navigator, 'clipboard', { value: { writeText }, configurable: true })
    renderPage()
    await screen.findByText('Claude Desktop')

    await user.click(within(rowOf('Claude Desktop')).getByRole('button', { name: 'client_id をコピー' }))

    expect(writeText).toHaveBeenCalledWith('client-public-1')
    expect(await screen.findByText('コピーしました')).toBeInTheDocument()
  })

  it('registers a public client trusted by default (the 信頼する checkbox is on) without showing a secret and refreshes the list', async () => {
    const fetchSpy = spyList()
    const createSpy = vi
      .spyOn(oauthClientsApi, 'createOAuthClient')
      .mockResolvedValue(createdResult({ client_id: 'new-client-id' }))
    const user = userEvent.setup()
    renderPage()
    await screen.findByText('Claude Desktop')
    const listCallsBefore = fetchSpy.mock.calls.length

    await user.click(screen.getByRole('button', { name: '登録' }))
    const dialog = await screen.findByRole('dialog')
    expect(within(dialog).getByRole('checkbox', { name: '信頼する' })).toBeChecked()
    expect(within(dialog).queryByText(/認定/)).not.toBeInTheDocument()
    await user.type(within(dialog).getByLabelText('名前'), 'テストアプリ')
    await user.type(
      within(dialog).getByLabelText('リダイレクトURL'),
      'https://example.com/callback{enter}{enter}https://example.com/other',
    )
    await user.click(within(dialog).getByRole('button', { name: '登録' }))

    await waitFor(() => {
      expect(createSpy).toHaveBeenCalledWith({
        name: 'テストアプリ',
        redirect_uris: ['https://example.com/callback', 'https://example.com/other'],
        is_confidential: false,
        is_trusted: true,
      })
    })
    expect(await within(dialog).findByText('OAuth2クライアントを登録しました')).toBeInTheDocument()
    expect(within(dialog).getByText('new-client-id')).toBeInTheDocument()
    expect(within(dialog).queryByText('クライアントシークレット')).not.toBeInTheDocument()
    expect(notify.success).toHaveBeenCalledWith('テストアプリを登録しました')
    await waitFor(() => expect(fetchSpy.mock.calls.length).toBeGreaterThan(listCallsBefore))
  })

  it('registers an untrusted client when the 信頼する checkbox is turned off', async () => {
    spyList()
    const createSpy = vi.spyOn(oauthClientsApi, 'createOAuthClient').mockResolvedValue(createdResult())
    const user = userEvent.setup()
    renderPage()
    await screen.findByText('Claude Desktop')

    await user.click(screen.getByRole('button', { name: '登録' }))
    const dialog = await screen.findByRole('dialog')
    await user.type(within(dialog).getByLabelText('名前'), 'テスト')
    await user.type(within(dialog).getByLabelText('リダイレクトURL'), 'https://example.com/cb')
    await user.click(within(dialog).getByRole('checkbox', { name: '信頼する' }))
    await user.click(within(dialog).getByRole('button', { name: '登録' }))

    await waitFor(() => expect(createSpy).toHaveBeenCalledWith(expect.objectContaining({ is_trusted: false })))
  })

  it('shows the client secret once for a confidential client and discards it on close without caching it', async () => {
    spyList()
    vi.spyOn(oauthClientsApi, 'createOAuthClient').mockResolvedValue(
      createdResult({
        client_id: 'conf-id',
        is_confidential: true,
        token_endpoint_auth_method: 'client_secret_basic',
        client_secret: 'secret-value-once',
      }),
    )
    const user = userEvent.setup()
    const queryClient = renderPage()
    await screen.findByText('Claude Desktop')

    await user.click(screen.getByRole('button', { name: '登録' }))
    const dialog = await screen.findByRole('dialog')
    await user.type(within(dialog).getByLabelText('名前'), '機密アプリ')
    await user.type(within(dialog).getByLabelText('リダイレクトURL'), 'https://example.com/callback')
    await user.click(within(dialog).getByRole('radio', { name: /機密/ }))
    await user.click(within(dialog).getByRole('button', { name: '登録' }))

    expect(await within(dialog).findByText('secret-value-once')).toBeInTheDocument()
    expect(within(dialog).getByText(/この1回しか表示されません/)).toBeInTheDocument()
    expect(within(dialog).getByText('conf-id')).toBeInTheDocument()

    const cached = JSON.stringify(queryClient.getQueryCache().getAll().map((query) => query.state.data))
    expect(cached).not.toContain('secret-value-once')

    // 右上の×(sr-onlyの「閉じる」)より前にある本文フッターの「閉じる」を押す。
    await user.click(within(dialog).getAllByRole('button', { name: '閉じる' })[0])

    expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
    expect(screen.queryByText('secret-value-once')).not.toBeInTheDocument()
    await waitFor(() => {
      expect(queryClient.getMutationCache().getAll()).toHaveLength(0)
    })
    expect(JSON.stringify(queryClient.getQueryCache().getAll().map((query) => query.state.data))).not.toContain(
      'secret-value-once',
    )
  })

  it('validates name and redirect URL on the client before calling the API', async () => {
    spyList()
    const createSpy = vi.spyOn(oauthClientsApi, 'createOAuthClient')
    const user = userEvent.setup()
    renderPage()
    await screen.findByText('Claude Desktop')

    await user.click(screen.getByRole('button', { name: '登録' }))
    const dialog = await screen.findByRole('dialog')
    await user.click(within(dialog).getByRole('button', { name: '登録' }))

    expect(within(dialog).getByText('名前を入力してください。')).toBeInTheDocument()
    expect(within(dialog).getByText('リダイレクトURLを1件以上入力してください。')).toBeInTheDocument()
    expect(createSpy).not.toHaveBeenCalled()
  })

  it('shows the same-name warning without blocking the registration', async () => {
    spyList()
    const user = userEvent.setup()
    renderPage()
    await screen.findByText('Claude Desktop')

    await user.click(screen.getByRole('button', { name: '登録' }))
    const dialog = await screen.findByRole('dialog')
    await user.type(within(dialog).getByLabelText('名前'), 'Claude Desktop')

    expect(
      within(dialog).getByText('同じ名前のOAuth2クライアントが既にあります。別のOAuth2クライアントとして登録されます。'),
    ).toBeInTheDocument()
    expect(within(dialog).getByRole('button', { name: '登録' })).toBeEnabled()
  })

  it('shows a redirect URL error from the backend under the field', async () => {
    spyList()
    vi.spyOn(oauthClientsApi, 'createOAuthClient').mockRejectedValue(
      new ApiError(422, '入力内容を確認してください。', {
        'redirect_uris.0': ['リダイレクトURLはhttps、またはlocalhostのURLで指定してください。'],
      }),
    )
    const user = userEvent.setup()
    renderPage()
    await screen.findByText('Claude Desktop')

    await user.click(screen.getByRole('button', { name: '登録' }))
    const dialog = await screen.findByRole('dialog')
    await user.type(within(dialog).getByLabelText('名前'), 'テスト')
    await user.type(within(dialog).getByLabelText('リダイレクトURL'), 'http://example.com/cb')
    await user.click(within(dialog).getByRole('button', { name: '登録' }))

    expect(
      await within(dialog).findByText('リダイレクトURLはhttps、またはlocalhostのURLで指定してください。'),
    ).toBeInTheDocument()
    expect(within(dialog).queryByText('入力内容を確認してください。')).not.toBeInTheDocument()
  })

  it('edits the name and redirect URLs only', async () => {
    spyList()
    const updateSpy = vi.spyOn(oauthClientsApi, 'updateOAuthClient').mockResolvedValue(clients[0])
    const user = userEvent.setup()
    renderPage()
    await screen.findByText('Claude Desktop')

    await openRowAction(user, 'Claude Desktop', '編集')
    const dialog = await screen.findByRole('dialog')
    expect(
      within(dialog).getByText('リダイレクトURLを変えても、発行済みのトークンは有効です。新しい許可から新しいURLになります。'),
    ).toBeInTheDocument()
    expect(within(dialog).getByLabelText('名前')).toHaveValue('Claude Desktop')
    await user.clear(within(dialog).getByLabelText('名前'))
    await user.type(within(dialog).getByLabelText('名前'), 'Claude Desktop 新')
    await user.click(within(dialog).getByRole('button', { name: '保存' }))

    await waitFor(() => {
      expect(updateSpy).toHaveBeenCalledWith('client-public-1', {
        name: 'Claude Desktop 新',
        redirect_uris: ['https://claude.ai/api/mcp/auth_callback'],
      })
    })
    expect(notify.success).toHaveBeenCalledWith('Claude Desktop 新を保存しました')
  })

  it('asks for confirmation with the connection count before deleting and refreshes the list', async () => {
    const fetchSpy = spyList()
    const deleteSpy = vi.spyOn(oauthClientsApi, 'deleteOAuthClient').mockResolvedValue(undefined)
    const user = userEvent.setup()
    renderPage()
    await screen.findByText('Claude Desktop')
    const listCallsBefore = fetchSpy.mock.calls.length

    await openRowAction(user, 'Claude Desktop', '削除する')
    const dialog = await screen.findByRole('dialog')
    expect(within(dialog).getByText('OAuth2クライアントを削除しますか?')).toBeInTheDocument()
    expect(within(dialog).getByText(/連携中の2件の連携も全て削除され、元に戻せません。/)).toBeInTheDocument()
    expect(deleteSpy).not.toHaveBeenCalled()

    await user.click(within(dialog).getByRole('button', { name: '削除する' }))

    await waitFor(() => expect(deleteSpy).toHaveBeenCalledWith('client-public-1'))
    expect(notify.success).toHaveBeenCalledWith('Claude Desktopを削除しました')
    await waitFor(() => expect(fetchSpy.mock.calls.length).toBeGreaterThan(listCallsBefore))
  })

  it('explains that an orphan client is cleaned up when deleted', async () => {
    spyList()
    const user = userEvent.setup()
    renderPage()
    await screen.findByText('Claude Desktop')

    await openRowAction(user, '消えたアプリ', '削除する')
    const dialog = await screen.findByRole('dialog')

    expect(within(dialog).getByText(/残っている連携を片付けます。/)).toBeInTheDocument()
  })

  it('does not use the retired words 認定・検証済み・接続先 on the screen', async () => {
    spyList()
    renderPage()
    await screen.findByText('Claude Desktop')

    expect(document.body.textContent).not.toMatch(/認定|検証済み|接続先/)
  })
})

describe('OAuthClient form helpers', () => {
  it('does not treat a 422 whose errors were all shown under fields as a remaining error', () => {
    expect(hasRemainingError(null)).toBe(false)
    expect(hasRemainingError(new ApiError(422, '入力内容を確認してください。', {}))).toBe(false)
    expect(hasRemainingError(new ApiError(422, '入力内容を確認してください。', { foo: ['x'] }))).toBe(true)
    expect(hasRemainingError(new ApiError(422, 'MCPに接続できませんでした。'))).toBe(true)
  })

  it('parses redirect URIs one per line and drops blank lines', () => {
    expect(parseRedirectUris('  https://a.example/cb \n\n\nhttp://localhost:3000/cb\n')).toEqual([
      'https://a.example/cb',
      'http://localhost:3000/cb',
    ])
    expect(parseRedirectUris('   \n  ')).toEqual([])
  })

  it('requires a non-blank name and at least one redirect URI', () => {
    expect(validateOAuthClientName('  ')).toBe('名前を入力してください。')
    expect(validateOAuthClientName('アプリ')).toBeNull()
    expect(validateRedirectUris('\n')).toBe('リダイレクトURLを1件以上入力してください。')
    expect(validateRedirectUris('https://a.example/cb')).toBeNull()
  })

  it('detects a same name ignoring surrounding spaces', () => {
    expect(hasSameNameClient(' Claude Desktop ', clients)).toBe(true)
    expect(hasSameNameClient('claude desktop', clients)).toBe(false)
    expect(hasSameNameClient('   ', clients)).toBe(false)
  })

  it('allows editing only for non-DCR clients that are not orphans', () => {
    expect(canEditOAuthClient(clients[0])).toBe(true)
    expect(canEditOAuthClient(clients[1])).toBe(false)
    expect(canEditOAuthClient(clients[2])).toBe(false)
  })

  it('describes the deletion result for zero connections and orphans, and says it is separate from blocking', () => {
    expect(deleteConfirmDescription(clients[1])).toBe(
      '「自動登録アプリ」を削除します。このOAuth2クライアントで連携中の連携はありません。削除すると元に戻せません。ブロックとは別の操作です。',
    )
    expect(deleteConfirmDescription(clients[2])).toContain('MCPに存在しないOAuth2クライアントです。')
  })

  it('validates the rule redirect URL on the client (https only, localhost http allowed, no query, fragment or wildcard)', () => {
    expect(validateRuleRedirectUrl('')).toBe('リダイレクトURLを入力してください。')
    expect(validateRuleRedirectUrl('https://agent.meta.ai/api/hatch/oauth/callback')).toBeNull()
    expect(validateRuleRedirectUrl('http://localhost:3000/cb')).toBeNull()
    expect(validateRuleRedirectUrl('http://example.com/cb')).toMatch(/https:\/\/ で始まるURL/)
    expect(validateRuleRedirectUrl('https://example.com/*')).toMatch(/ワイルドカード/)
    expect(validateRuleRedirectUrl('https://example.com/cb?x=1')).toMatch(/クエリ/)
    expect(validateRuleLabel('  ')).toBe('名前を入力してください。')
    expect(validateRuleLabel('Muse')).toBeNull()
  })
})

describe('registrationLabel', () => {
  it('is decided by registered_via only', () => {
    expect(registrationLabel({ ...clients[0], registered_via: 'dcr', client_state: state({ trust_basis: 'admin_registered' }) })).toBe('自動(DCR)')
    expect(registrationLabel({ ...clients[0], registered_via: 'admin', client_state: state({ trust_basis: 'pre_registered' }) })).toBe('管理者')
    expect(registrationLabel({ ...clients[0], registered_via: 'pre_registered', client_state: state({ trust_basis: 'none' }) })).toBe('事前登録')
  })
})

describe('OAuth2クライアント管理メニュー', () => {
  const item = adminNavGroups.flatMap((group) => group.items).find((candidate) => candidate.to === '/admin/oauth-clients')

  it('is in the system group and gated by oauth_client.manage with the integration feature', () => {
    expect(item).toBeDefined()
    expect(item?.label).toBe('OAuth2クライアント')
    expect(item?.permission).toBe('oauth_client.manage')
    expect(item?.feature).toBe('administration.settings')
    expect(adminNavGroups.find((group) => group.label === 'システム')?.items).toContain(item)
  })

  it('is shown only to users with the permission and the feature', () => {
    if (!item) throw new Error('menu item not found')
    const withPermission = {
      effective_features: ['administration.settings'],
      effective_permissions: ['oauth_client.manage'],
    } as unknown as User
    const withoutPermission = {
      effective_features: ['administration.settings'],
      effective_permissions: ['integration.manage'],
    } as unknown as User

    expect(canAccessAdminItem(withPermission, item)).toBe(true)
    expect(canAccessAdminItem(withoutPermission, item)).toBe(false)
    expect(canAccessAdminItem(null, item)).toBe(false)
  })
})
